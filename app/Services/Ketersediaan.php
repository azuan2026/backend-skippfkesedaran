<?php

namespace App\Services;

use App\Enums\JenisItem;
use App\Enums\PinjamanStatus;
use App\Enums\UnitStatus;
use App\Models\InventoriItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Kira berapa unit/kuantiti item boleh dipinjam bagi julat tarikh (termasuk hari mula & akhir).
 *
 * Tempahan = pinjaman Diluluskan, Dikeluarkan atau Lewat yang bertindih tarikh.
 * Pinjaman Lewat dianggap berterusan sehingga barang dipulangkan.
 * Permohonan yang belum diluluskan tidak menempah (disemak semula semasa kelulusan).
 */
class Ketersediaan
{
    /**
     * @param  list<string>  $itemIds
     * @return array<string, array{kapasiti: int, ditempah: int, tersedia: int}>
     */
    public function forItems(array $itemIds, Carbon $dari, Carbon $hingga, ?string $kecualiPinjamanId = null): array
    {
        if ($itemIds === []) {
            return [];
        }

        $items = InventoriItem::query()->whereKey($itemIds)->get(['id', 'jenis', 'kuantiti'])->keyBy('id');

        // Kapasiti unit: dalam stor + sedang dipinjam (bukan penyelenggaraan / hilang / dilupus)
        $unitCapacity = DB::table('inventori_unit')
            ->whereIn('item_id', $itemIds)
            ->whereIn('status', [UnitStatus::DalamStor->value, UnitStatus::Dipinjam->value])
            ->groupBy('item_id')->selectRaw('item_id, count(*) as n')->pluck('n', 'item_id');

        // Pukal yang sedang di luar (akan kembali ke stor)
        $pukalOut = DB::table('pinjaman_item as pi')
            ->join('pinjaman as p', 'p.id', '=', 'pi.pinjaman_id')
            ->whereIn('pi.item_id', $itemIds)
            ->whereIn('p.status', PinjamanStatus::values(PinjamanStatus::out()))
            ->where('pi.selesai', false)
            ->groupBy('pi.item_id')
            ->selectRaw('pi.item_id, sum(pi.kuantiti_keluar - pi.kuantiti_pulang) as n')
            ->pluck('n', 'item_id');

        // Tempahan bertindih
        $rows = DB::table('pinjaman_item as pi')
            ->join('pinjaman as p', 'p.id', '=', 'pi.pinjaman_id')
            ->whereIn('pi.item_id', $itemIds)
            ->whereIn('p.status', PinjamanStatus::values(PinjamanStatus::reserving()))
            ->when($kecualiPinjamanId, fn ($q, $id) => $q->where('p.id', '!=', $id))
            ->where('p.tarikh_ambil', '<=', $hingga->toDateString())
            ->where(fn ($q) => $q->where('p.tarikh_pulang', '>=', $dari->toDateString())
                ->orWhere('p.status', PinjamanStatus::Lewat->value))
            ->select([
                'pi.id', 'pi.item_id', 'pi.kuantiti', 'pi.kuantiti_keluar', 'pi.selesai', 'p.status',
                DB::raw('(select count(*) from pinjaman_unit pu where pu.pinjaman_item_id = pi.id and pu.pulang_pada is null) as unit_keluar'),
            ])
            ->get();

        $reserved = [];
        foreach ($rows as $r) {
            /** @var InventoriItem|null $item */
            $item = $items->get($r->item_id);
            if (! $item) {
                continue;
            }
            $issued = $r->status !== PinjamanStatus::Diluluskan->value;
            $qty = match (true) {
                ! $issued => (int) $r->kuantiti,
                $item->jenis === JenisItem::Pukal => $r->selesai ? 0 : (int) $r->kuantiti_keluar,
                default => (int) $r->unit_keluar,
            };
            $reserved[$r->item_id] = ($reserved[$r->item_id] ?? 0) + $qty;
        }

        $out = [];
        foreach ($items as $id => $item) {
            $capacity = $item->jenis === JenisItem::Pukal
                ? $item->kuantiti + (int) ($pukalOut[$id] ?? 0)
                : (int) ($unitCapacity[$id] ?? 0);
            $taken = $reserved[$id] ?? 0;
            $out[$id] = ['kapasiti' => $capacity, 'ditempah' => $taken, 'tersedia' => max(0, $capacity - $taken)];
        }

        return $out;
    }
}
