<?php

namespace App\Http\Controllers;

use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use App\Services\KuotaStoran;
use App\Services\SkuKalkulator;
use App\Services\Statistik;
use App\Services\Xlsx;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Statistik penuh (Fasa 3) — Penyelaras & Superadmin. */
class StatistikController extends Controller
{
    private const JENIS_BAHAN = ['poster' => 'Poster', 'gambar' => 'Gambar', 'video' => 'Video', 'dokumen' => 'Dokumen'];

    public function __construct(private Statistik $statistik) {}

    /** Penggunaan storan fail (+ backup) berbanding had kuota. */
    public function storan(KuotaStoran $kuota): JsonResponse
    {
        return response()->json(['data' => $kuota->ringkasan()]);
    }

    public function index(Request $request): JsonResponse
    {
        [$dari, $hingga] = $this->julat($request);

        return response()->json(['data' => $this->statistik->untuk($this->cawangan($request), $dari, $hingga)]);
    }

    /** Eksport Excel — angka daripada fungsi yang sama dengan paparan. */
    public function export(Request $request, SkuKalkulator $kira): BinaryFileResponse
    {
        [$dari, $hingga] = $this->julat($request);
        $cawangan = $this->cawangan($request);
        $d = $this->statistik->untuk($cawangan, $dari, $hingga);
        $r = $d['ringkasan'];
        $xlsx = (new Xlsx)
            ->helaian('Ringkasan', [
                ['Perkara', 'Nilai'],
                ['Julat tarikh', "{$dari} hingga {$hingga}"],
                ['Event selesai (laporan dihantar)', $r['eventSelesai']],
                ['Event tamat, laporan belum dihantar', $r['eventBelumLapor']],
                ['Peserta dicapai', $r['peserta']],
                ['Bahan diluluskan', $r['bahanDiluluskan']],
                ['Muat turun bahan', $r['muatTurun']],
                ['Pinjaman barang dikeluarkan', $r['pinjaman']],
                ['Dijana pada', now(Statistik::TZ)->format('d/m/Y H:i')],
            ])
            ->helaian('Event ikut jenis', [['Jenis', 'Bil. event', 'Peserta'], ...array_map(fn ($x) => [$x['nama'], $x['n'], $x['peserta']], $d['eventIkutJenis'])])
            ->helaian('Event ikut bulan', [['Bulan', 'Bil. event', 'Peserta'], ...array_map(fn ($x) => [$x['bulan'], $x['n'], $x['peserta']], $d['eventIkutBulan'])])
            ->helaian('Event ikut daerah', [['Daerah', 'Bil. event', 'Peserta'], ...array_map(fn ($x) => [$x['nama'], $x['n'], $x['peserta']], $d['eventIkutDaerah'])])
            ->helaian('Bahan ikut jenis', [['Jenis', 'Bil. bahan diluluskan'], ...array_map(fn ($x) => [self::JENIS_BAHAN[$x['nama']] ?? $x['nama'], $x['n']], $d['bahanIkutJenis'])])
            ->helaian('Bahan paling dimuat turun', [['Bahan', 'Jenis', 'Muat turun'], ...array_map(fn ($x) => [$x['nama'], self::JENIS_BAHAN[$x['jenis']] ?? $x['jenis'], $x['n']], $d['bahanPopular'])])
            ->helaian('Inventori kerap dipinjam', [['Kod', 'Item', 'Bil. pinjaman', 'Kuantiti dikeluarkan'], ...array_map(fn ($x) => [$x['kod'], $x['nama'], $x['n'], $x['kuantiti']], $d['inventoriPopular'])]);

        $tahun = (int) substr($hingga, 0, 4);
        $this->helaianSku($xlsx, $kira, $cawangan, $tahun);

        AuditLog::record($request->user()?->getAuthIdentifier(), 'statistik.eksport', 'statistik', null, ['dari' => $dari, 'hingga' => $hingga]);

        return $xlsx->muatTurun("statistik-kesedaran-{$dari}-hingga-{$hingga}.xlsx");
    }

    /** Eksport SKU semua pegawai bagi satu tahun. */
    public function exportSku(Request $request, SkuKalkulator $kira): BinaryFileResponse
    {
        $tahun = (int) ($request->validate(['tahun' => ['required', 'integer', 'between:2020,2100']])['tahun']);
        $xlsx = new Xlsx;
        $this->helaianSku($xlsx, $kira, $this->cawangan($request), $tahun);

        AuditLog::record($request->user()?->getAuthIdentifier(), 'sku.eksport', 'sku', null, ['tahun' => $tahun]);

        return $xlsx->muatTurun("sku-{$tahun}.xlsx");
    }

    private function helaianSku(Xlsx $xlsx, SkuKalkulator $kira, string $cawangan, int $tahun): void
    {
        $petunjuk = $kira->petunjuk($cawangan);
        $pegawai = User::query()->where('status', UserStatus::Aktif)->where('cawangan_id', $cawangan)->orderBy('name')->get(['id', 'name', 'jawatan']);
        $bulanan = $kira->bulanan($cawangan, $tahun, $petunjuk, $pegawai->pluck('id')->all());
        $sasaran = $kira->sasaran($petunjuk->pluck('id')->all(), $tahun);

        $tajuk = ['Pegawai', 'Jawatan'];
        foreach ($petunjuk as $p) {
            array_push($tajuk, "{$p->kod} {$p->nama}", "{$p->kod} sasaran", "{$p->kod} %");
        }
        $baris = [$tajuk];
        foreach ($pegawai as $u) {
            $row = [$u->name, $u->jawatan];
            foreach (SkuKalkulator::baris($petunjuk, $bulanan, $sasaran, $u->id) as $n) {
                array_push($row, $n['pencapaian'], $n['sasaran'], $n['peratus']);
            }
            $baris[] = $row;
        }
        $xlsx->helaian("SKU {$tahun}", $baris);
    }

    /** @return array{0: string, 1: string} */
    private function julat(Request $request): array
    {
        $kini = now(Statistik::TZ);
        $f = $request->validate([
            'dari' => ['nullable', 'date_format:Y-m-d'],
            'hingga' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:dari'],
        ], ['hingga.after_or_equal' => 'Tarikh akhir mesti selepas tarikh mula.']);
        $dari = $f['dari'] ?? $kini->copy()->startOfYear()->toDateString();
        $hingga = $f['hingga'] ?? $kini->toDateString();
        if (Carbon::parse($dari)->diffInDays(Carbon::parse($hingga)) > 366 * 3) {
            abort(response()->json(['error' => 'julat', 'message' => 'Julat maksimum 3 tahun.', 'errors' => ['hingga' => ['Julat maksimum 3 tahun.']]], 422));
        }

        return [$dari, $hingga];
    }

    private function cawangan(Request $request): string
    {
        /** @var User $me */
        $me = $request->user();

        return Event::cawanganOf($me);
    }
}
