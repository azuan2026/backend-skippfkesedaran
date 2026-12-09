<?php

namespace App\Services;

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Enums\FormulaSku;
use App\Models\SkuPetunjuk;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kiraan SKU automatik dari rekod disahkan sahaja (event Selesai, bahan Diluluskan),
 * dipecahkan ikut bulan (waktu Malaysia) supaya paparan bulan/suku/tahun dikira dari data sama.
 */
class SkuKalkulator
{
    public const TZ = 'Asia/Kuala_Lumpur';

    /** @return Collection<int, SkuPetunjuk> */
    public function petunjuk(string $cawangan, bool $aktifSahaja = true): Collection
    {
        return SkuPetunjuk::query()->with('jenisEvent')->where('cawangan_id', $cawangan)
            ->when($aktifSahaja, fn ($q) => $q->where('aktif', true))
            ->orderBy('susunan')->orderBy('kod')->get();
    }

    /**
     * Pencapaian bulanan: [userId][petunjukId] => list<int> (12 bulan, Jan = indeks 0).
     *
     * @param  Collection<int, SkuPetunjuk>  $petunjuk
     * @param  list<string>|null  $userIds  null = semua pegawai
     * @return array<string, array<int, list<int>>>
     */
    public function bulanan(string $cawangan, int $tahun, Collection $petunjuk, ?array $userIds = null): array
    {
        $out = [];
        foreach ($petunjuk as $p) {
            foreach ($this->query($p, $cawangan, $tahun, $userIds)->get() as $row) {
                /** @var object{user_id: string, bulan: int|string, n: int|string} $row */
                $out[$row->user_id][$p->id] ??= array_fill(0, 12, 0);
                $out[$row->user_id][$p->id][(int) $row->bulan - 1] += (int) $row->n;
            }
        }

        return $out;
    }

    /**
     * Sasaran berkesan: [petunjukId][userId] => int; kunci '*' = sasaran lalai.
     *
     * @param  list<int>  $petunjukIds
     * @return array<int, array<string, int>>
     */
    public function sasaran(array $petunjukIds, int $tahun): array
    {
        $out = [];
        DB::table('sku_sasaran')->whereIn('petunjuk_id', $petunjukIds)->where('tahun', $tahun)->get()
            ->each(function (object $r) use (&$out) {
                /** @var object{petunjuk_id: int, user_id: string|null, sasaran: int} $r */
                $out[$r->petunjuk_id][$r->user_id ?? '*'] = (int) $r->sasaran;
            });

        return $out;
    }

    /**
     * @param  array<int, array<string, int>>  $sasaran
     */
    public static function sasaranUntuk(array $sasaran, int $petunjukId, string $userId): ?int
    {
        return $sasaran[$petunjukId][$userId] ?? $sasaran[$petunjukId]['*'] ?? null;
    }

    /**
     * Baris pencapaian bagi seorang pegawai.
     *
     * @param  Collection<int, SkuPetunjuk>  $petunjuk
     * @param  array<string, array<int, list<int>>>  $bulanan
     * @param  array<int, array<string, int>>  $sasaran
     * @return list<array<string, mixed>>
     */
    public static function baris(Collection $petunjuk, array $bulanan, array $sasaran, string $userId): array
    {
        return $petunjuk->map(function (SkuPetunjuk $p) use ($bulanan, $sasaran, $userId) {
            $bulan = $bulanan[$userId][$p->id] ?? array_fill(0, 12, 0);
            $capai = array_sum($bulan);
            $target = self::sasaranUntuk($sasaran, $p->id, $userId);

            return [
                'petunjukId' => $p->id,
                'sasaran' => $target,
                'pencapaian' => $capai,
                'peratus' => $target ? (int) round($capai / $target * 100) : null,
                'bulanan' => $bulan,
            ];
        })->values()->all();
    }

    /** @param list<string>|null $userIds */
    private function query(SkuPetunjuk $p, string $cawangan, int $tahun, ?array $userIds): Builder
    {
        $dari = Carbon::create($tahun, 1, 1, 0, 0, 0, self::TZ)->utc();
        $hingga = $dari->copy()->addYear();
        $bulanEvent = "extract(month from e.mula at time zone '".self::TZ."')::int";

        if ($p->formula === FormulaSku::BahanDihasilkan) {
            return DB::table('bahan')
                ->selectRaw('dimuat_naik_oleh as user_id, extract(month from tarikh)::int as bulan, count(*) as n')
                ->where('cawangan_id', $cawangan)
                ->where('status', BahanStatus::Diluluskan->value)
                ->whereNull('deleted_at')
                ->whereBetween('tarikh', ["{$tahun}-01-01", "{$tahun}-12-31"])
                ->when($p->jenis_bahan, fn (Builder $q, $j) => $q->where('jenis', $j->value))
                ->when($userIds !== null, fn (Builder $q) => $q->whereIn('dimuat_naik_oleh', $userIds ?? []))
                ->groupByRaw('1, 2');
        }

        $base = DB::table('events as e')
            ->where('e.cawangan_id', $cawangan)
            ->where('e.status', EventStatus::Selesai->value)
            ->where('e.mula', '>=', $dari)->where('e.mula', '<', $hingga)
            ->when($p->jenis_event_id, fn (Builder $q, $j) => $q->where('e.jenis_event_id', $j));

        return match ($p->formula) {
            FormulaSku::EventPic => $base
                ->selectRaw("e.pic_id as user_id, {$bulanEvent} as bulan, count(*) as n")
                ->when($userIds !== null, fn (Builder $q) => $q->whereIn('e.pic_id', $userIds ?? []))
                ->groupByRaw('1, 2'),
            FormulaSku::PesertaPic => $base
                ->join('event_laporan as l', 'l.event_id', '=', 'e.id')
                ->selectRaw("e.pic_id as user_id, {$bulanEvent} as bulan, sum(l.peserta_sebenar) as n")
                ->when($userIds !== null, fn (Builder $q) => $q->whereIn('e.pic_id', $userIds ?? []))
                ->groupByRaw('1, 2'),
            FormulaSku::EventTerlibat => $base
                ->joinSub(
                    DB::table('events')->select('id as event_id', 'pic_id as user_id')
                        ->union(DB::table('event_pegawai')->select('event_id', 'user_id')),
                    't', 't.event_id', '=', 'e.id',
                )
                ->selectRaw("t.user_id, {$bulanEvent} as bulan, count(distinct e.id) as n")
                ->when($userIds !== null, fn (Builder $q) => $q->whereIn('t.user_id', $userIds ?? []))
                ->groupByRaw('1, 2'),
        };
    }
}
