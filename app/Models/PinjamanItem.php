<?php

namespace App\Models;

use App\Enums\JenisItem;
use App\Services\BahanStorage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Baris permohonan pinjaman.
 *
 * @property int $id
 * @property string $pinjaman_id
 * @property string $item_id
 * @property int $kuantiti
 * @property int $kuantiti_keluar
 * @property int $kuantiti_pulang
 * @property bool $selesai
 * @property string|null $catatan_pulang
 * @property-read InventoriItem $item
 * @property-read Pinjaman $pinjaman
 * @property-read Collection<int, PinjamanUnit> $units
 */
class PinjamanItem extends Model
{
    public $timestamps = false;

    protected $table = 'pinjaman_item';

    protected $fillable = ['pinjaman_id', 'item_id', 'kuantiti', 'kuantiti_keluar', 'kuantiti_pulang', 'selesai', 'catatan_pulang'];

    protected function casts(): array
    {
        return [
            'kuantiti' => 'integer', 'kuantiti_keluar' => 'integer', 'kuantiti_pulang' => 'integer', 'selesai' => 'boolean',
        ];
    }

    /** @return BelongsTo<InventoriItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoriItem::class, 'item_id')->withTrashed();
    }

    /** @return BelongsTo<Pinjaman, $this> */
    public function pinjaman(): BelongsTo
    {
        return $this->belongsTo(Pinjaman::class);
    }

    /** @return HasMany<PinjamanUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(PinjamanUnit::class, 'pinjaman_item_id')->orderBy('id');
    }

    /** Bilangan yang dikeluarkan (unit atau kuantiti pukal). */
    public function keluar(): int
    {
        return $this->item->jenis === JenisItem::Pukal ? $this->kuantiti_keluar : $this->units->count();
    }

    /** Baris ini masih ada barang di luar? */
    public function outstanding(): bool
    {
        if ($this->item->jenis === JenisItem::Pukal) {
            return $this->kuantiti_keluar > 0 && ! $this->selesai;
        }

        return $this->units->contains(fn (PinjamanUnit $u) => $u->pulang_pada === null);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $item = $this->item;

        return [
            'id' => $this->id,
            'item' => [
                'id' => $item->id, 'kod' => $item->kod, 'nama' => $item->nama, 'jenis' => $item->jenis->value,
                'thumbnailUrl' => $item->thumbnail_key ? app(BahanStorage::class)->presignGet($item->thumbnail_key) : null,
            ],
            'kuantiti' => $this->kuantiti,
            'keluar' => $this->keluar(),
            'kuantitiPulang' => $this->kuantiti_pulang,
            'selesai' => $item->jenis === JenisItem::Pukal ? $this->selesai : ! $this->outstanding() && $this->units->isNotEmpty(),
            'catatanPulang' => $this->catatan_pulang,
            'units' => $this->units->map->toApi()->values()->all(),
        ];
    }
}
