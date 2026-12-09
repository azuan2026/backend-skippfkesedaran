<?php

namespace App\Services;

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Statistik cawangan bagi julat tarikh (waktu Malaysia, termasuk kedua-dua hujung).
 * Satu sumber untuk paparan dashboard dan eksport — supaya angka sentiasa sepadan.
 */
class Statistik
{
    public const TZ = 'Asia/Kuala_Lumpur';

    private const TOP = 10;

    /** @return array<string, mixed> */
    public function untuk(string $cawangan, string $dari, string $hingga): array
    {
        $mula = Carbon::parse($dari, self::TZ)->startOfDay()->utc();
        $tamat = Carbon::parse($hingga, self::TZ)->addDay()->startOfDay()->utc();
        $bulanSql = "to_char(e.mula at time zone '".self::TZ."', 'YYYY-MM')";

        $selesai = fn () => DB::table('events as e')->where('e.cawangan_id', $cawangan)
            ->where('e.status', EventStatus::Selesai->value)
            ->where('e.mula', '>=', $mula)->where('e.mula', '<', $tamat);
        $peserta = fn (Builder $q) => $q->leftJoin('event_laporan as l', 'l.event_id', '=', 'e.id');

        $bahanLulus = fn () => DB::table('bahan as b')->where('b.cawangan_id', $cawangan)
            ->where('b.status', BahanStatus::Diluluskan->value)->whereNull('b.deleted_at')
            ->whereBetween('b.tarikh', [$dari, $hingga]);

        $muatTurun = fn () => DB::table('bahan_akses as a')->join('bahan as b', 'b.id', '=', 'a.bahan_id')
            ->where('b.cawangan_id', $cawangan)->whereIn('a.jenis', ['muat_turun', 'zip'])
            ->where('a.created_at', '>=', $mula)->where('a.created_at', '<', $tamat);

        $pinjaman = fn () => DB::table('pinjaman as p')->where('p.cawangan_id', $cawangan)
            ->whereNotNull('p.dikeluarkan_pada')
            ->where('p.dikeluarkan_pada', '>=', $mula)->where('p.dikeluarkan_pada', '<', $tamat);

        $ikutBulan = $peserta($selesai())
            ->selectRaw("{$bulanSql} as bulan, count(*) as n, coalesce(sum(l.peserta_sebenar), 0) as peserta")
            ->groupByRaw('1')->get()->keyBy('bulan');

        return [
            'julat' => ['dari' => $dari, 'hingga' => $hingga],
            'ringkasan' => [
                'eventSelesai' => $selesai()->count(),
                'eventBelumLapor' => DB::table('events')->where('cawangan_id', $cawangan)
                    ->where('status', EventStatus::Diluluskan->value)
                    ->where('mula', '>=', $mula)->where('mula', '<', $tamat)->where('tamat', '<=', now())->count(),
                'peserta' => (int) $peserta($selesai())->sum('l.peserta_sebenar'),
                'bahanDiluluskan' => $bahanLulus()->count(),
                'muatTurun' => $muatTurun()->count(),
                'pinjaman' => $pinjaman()->count(),
            ],
            'eventIkutJenis' => $peserta($selesai())->join('jenis_event as j', 'j.id', '=', 'e.jenis_event_id')
                ->selectRaw('j.nama, count(*) as n, coalesce(sum(l.peserta_sebenar), 0) as peserta')
                ->groupBy('j.nama')->orderByDesc('n')->orderBy('j.nama')->get()->map($this->baris(...))->all(),
            'eventIkutDaerah' => $peserta($selesai())->join('daerah as d', 'd.id', '=', 'e.daerah_id')
                ->selectRaw('d.nama, count(*) as n, coalesce(sum(l.peserta_sebenar), 0) as peserta')
                ->groupBy('d.nama')->orderByDesc('n')->orderBy('d.nama')->get()->map($this->baris(...))->all(),
            'eventIkutBulan' => array_map(fn (string $b) => [
                'bulan' => $b, 'n' => (int) ($ikutBulan[$b]->n ?? 0), 'peserta' => (int) ($ikutBulan[$b]->peserta ?? 0),
            ], $this->senaraiBulan($dari, $hingga)),
            'bahanIkutJenis' => $bahanLulus()->selectRaw('b.jenis as nama, count(*) as n')
                ->groupBy('b.jenis')->orderByDesc('n')->orderBy('b.jenis')->get()
                ->map(fn (object $r) => ['nama' => (string) $r->nama, 'n' => (int) $r->n])->all(),
            'bahanPopular' => $muatTurun()->whereNull('b.deleted_at')
                ->selectRaw('b.id, b.tajuk as nama, b.jenis, count(*) as n')
                ->groupBy('b.id', 'b.tajuk', 'b.jenis')->orderByDesc('n')->orderBy('b.tajuk')->limit(self::TOP)->get()
                ->map(fn (object $r) => ['id' => (string) $r->id, 'nama' => (string) $r->nama, 'jenis' => (string) $r->jenis, 'n' => (int) $r->n])->all(),
            'inventoriPopular' => $pinjaman()->join('pinjaman_item as pi', 'pi.pinjaman_id', '=', 'p.id')
                ->join('inventori_item as i', 'i.id', '=', 'pi.item_id')
                // kuantiti: pukal = kuantiti_keluar; berunit = bilangan unit diimbas keluar
                ->leftJoinSub(DB::table('pinjaman_unit')->selectRaw('pinjaman_item_id, count(*) as c')->groupBy('pinjaman_item_id'), 'pu', 'pu.pinjaman_item_id', '=', 'pi.id')
                ->selectRaw('i.id, i.kod, i.nama, count(distinct p.id) as n, coalesce(sum(pi.kuantiti_keluar + coalesce(pu.c, 0)), 0) as kuantiti')
                ->groupBy('i.id', 'i.kod', 'i.nama')->orderByDesc('n')->orderBy('i.nama')->limit(self::TOP)->get()
                ->map(fn (object $r) => [
                    'id' => (string) $r->id, 'kod' => (string) $r->kod, 'nama' => (string) $r->nama,
                    'n' => (int) $r->n, 'kuantiti' => (int) $r->kuantiti,
                ])->all(),
        ];
    }

    /** @return array{nama: string, n: int, peserta: int} */
    private function baris(object $r): array
    {
        /** @var object{nama: string, n: int|string, peserta: int|string} $r */
        return ['nama' => $r->nama, 'n' => (int) $r->n, 'peserta' => (int) $r->peserta];
    }

    /** @return list<string> YYYY-MM bagi setiap bulan dalam julat */
    private function senaraiBulan(string $dari, string $hingga): array
    {
        $out = [];
        $b = Carbon::parse($dari)->startOfMonth();
        $akhir = Carbon::parse($hingga)->startOfMonth();
        while ($b <= $akhir) {
            $out[] = $b->format('Y-m');
            $b->addMonth();
        }

        return $out;
    }
}
