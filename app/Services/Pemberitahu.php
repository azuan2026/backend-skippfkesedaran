<?php

namespace App\Services;

use App\Enums\EventStatus;
use App\Enums\PinjamanStatus;
use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Event;
use App\Models\Pinjaman;
use App\Models\User;
use App\Notifications\LaporanTertunggak;
use App\Notifications\Notifikasi;
use App\Notifications\PeringatanEvent;
use App\Notifications\PinjamanLewat;
use App\Notifications\TugasanEvent;
use Illuminate\Support\Carbon;

/**
 * Notifikasi emel berjadual & penugasan. Notifikasi berjadual dihantar sekali bagi setiap
 * kunci (notifikasi_log), jadi arahan boleh dijalankan berulang kali dengan selamat.
 */
class Pemberitahu
{
    private const TZ = 'Asia/Kuala_Lumpur';

    /**
     * Maklumkan PIC & pegawai yang baru ditugaskan.
     *
     * @param  list<string>  $pegawaiLama
     */
    public function tugasan(Event $event, ?string $picLama, array $pegawaiLama, ?string $pelaku): void
    {
        if (! in_array($event->status, [EventStatus::Cadangan, EventStatus::Diluluskan], true)) {
            return;
        }
        $event->load(['pic', 'pegawai']); // muat penuh (bukan lajur terhad)
        if ($event->pic_id !== $picLama) {
            Notifikasi::kepada([$event->pic], new TugasanEvent($event, true), $pelaku);
        }
        $baru = $event->pegawai->reject(fn (User $u) => $u->id === $event->pic_id || in_array($u->id, $pegawaiLama, true));
        Notifikasi::kepada($baru, new TugasanEvent($event, false), $pelaku);
    }

    /** @return array{peringatan: int, laporan: int, pinjaman: int} */
    public function harian(): array
    {
        return [
            'peringatan' => $this->peringatanEvent(),
            'laporan' => $this->laporanTertunggak(),
            'pinjaman' => $this->pinjamanLewat(),
        ];
    }

    public function peringatanEvent(): int
    {
        $today = now(self::TZ)->startOfDay();
        $n = 0;
        foreach ((array) config('notifikasi.peringatan_event_hari') as $hari) {
            $hari = (int) $hari;
            $start = $today->copy()->addDays($hari);
            Event::query()->with(['pic', 'pegawai', 'lokasi', 'daerah'])
                ->where('status', EventStatus::Diluluskan->value)
                ->whereBetween('mula', [$start->copy()->utc(), $start->copy()->endOfDay()->utc()])
                ->each(function (Event $e) use ($hari, &$n) {
                    foreach ($e->pegawai->push($e->pic)->filter()->unique('id') as $u) {
                        $n += (int) Notifikasi::sekali("event-ingat:{$e->id}:{$hari}", $u, new PeringatanEvent($e, $hari));
                    }
                });
        }

        return $n;
    }

    public function laporanTertunggak(): int
    {
        $selang = max(1, (int) config('notifikasi.laporan_selang_hari'));
        $today = now(self::TZ)->startOfDay();
        $n = 0;
        Event::query()->with('pic')->where('status', EventStatus::Diluluskan->value)
            ->where('tamat', '<', $today->copy()->utc())
            ->each(function (Event $e) use ($today, $selang, &$n) {
                $hari = (int) $e->tamat->copy()->setTimezone(self::TZ)->startOfDay()->diffInDays($today);
                if ($hari < 1 || ! $e->pic) {
                    return;
                }
                $bucket = intdiv($hari - 1, $selang);
                $n += (int) Notifikasi::sekali("laporan-lewat:{$e->id}:{$bucket}", $e->pic, new LaporanTertunggak($e, $hari));
            });

        return $n;
    }

    public function pinjamanLewat(): int
    {
        $selang = max(1, (int) config('notifikasi.pinjaman_lewat_selang_hari'));
        $today = now(self::TZ)->startOfDay();
        $n = 0;
        $storByCawangan = [];
        Pinjaman::query()->with(['pemohon', 'baris.item', 'baris.units'])
            ->where('status', PinjamanStatus::Lewat->value)
            ->each(function (Pinjaman $p) use ($today, $selang, &$n, &$storByCawangan) {
                $hari = (int) Carbon::parse($p->tarikh_pulang->toDateString(), self::TZ)->diffInDays($today);
                if ($hari < 1) {
                    return;
                }
                $bucket = intdiv($hari - 1, $selang);
                $n += (int) Notifikasi::sekali("pinjaman-lewat:{$p->id}:{$bucket}", $p->pemohon, new PinjamanLewat($p, $hari, false));
                $stor = $storByCawangan[$p->cawangan_id] ??= $this->storFor($p->cawangan_id);
                foreach ($stor as $u) {
                    if ($u->id !== $p->pemohon_id) {
                        $n += (int) Notifikasi::sekali("pinjaman-lewat-stor:{$p->id}:{$bucket}", $u, new PinjamanLewat($p, $hari, true));
                    }
                }
            });

        return $n;
    }

    /** @return list<User> */
    private function storFor(string $cawanganId): array
    {
        return User::query()->where('status', UserStatus::Aktif->value)
            ->whereHas('roleRows', fn ($q) => $q->where('role', Role::PengurusStor->value))
            ->get()->filter(fn (User $u) => Event::cawanganOf($u) === $cawanganId)->values()->all();
    }
}
