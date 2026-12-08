<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $pinjaman_item_id
 * @property string $unit_id
 * @property Carbon $keluar_pada
 * @property Carbon|null $pulang_pada
 * @property string|null $keadaan_pulang
 * @property string|null $catatan
 * @property string|null $dipulangkan_kepada
 * @property-read InventoriUnit $unit
 * @property-read PinjamanItem $baris
 */
class PinjamanUnit extends Model
{
    public $timestamps = false;

    protected $table = 'pinjaman_unit';

    protected $fillable = ['pinjaman_item_id', 'unit_id', 'keluar_pada', 'pulang_pada', 'keadaan_pulang', 'catatan', 'dipulangkan_kepada'];

    protected function casts(): array
    {
        return ['keluar_pada' => 'datetime', 'pulang_pada' => 'datetime'];
    }

    /** @return BelongsTo<InventoriUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(InventoriUnit::class, 'unit_id');
    }

    /** @return BelongsTo<PinjamanItem, $this> */
    public function baris(): BelongsTo
    {
        return $this->belongsTo(PinjamanItem::class, 'pinjaman_item_id');
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'unit' => ['id' => $this->unit->id, 'kod' => $this->unit->kod, 'status' => $this->unit->status->value],
            'keluarPada' => $this->keluar_pada->toIso8601String(),
            'pulangPada' => $this->pulang_pada?->toIso8601String(),
            'keadaan' => $this->keadaan_pulang,
            'catatan' => $this->catatan,
        ];
    }
}
