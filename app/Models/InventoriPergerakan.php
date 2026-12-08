<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Sejarah pergerakan item (append-only).
 *
 * @property int $id
 * @property string $item_id
 * @property string|null $unit_id
 * @property string $jenis
 * @property int|null $kuantiti
 * @property string|null $dari
 * @property string|null $ke
 * @property string|null $catatan
 * @property string|null $pinjaman_id
 * @property string|null $user_id
 * @property Carbon $created_at
 * @property-read InventoriUnit|null $unit
 * @property-read User|null $user
 */
class InventoriPergerakan extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'inventori_pergerakan';

    protected $fillable = ['item_id', 'unit_id', 'jenis', 'kuantiti', 'dari', 'ke', 'catatan', 'pinjaman_id', 'user_id'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'kuantiti' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Sejarah pergerakan tidak boleh diubah.'));
    }

    /** @return BelongsTo<InventoriUnit, $this> */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(InventoriUnit::class, 'unit_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'jenis' => $this->jenis,
            'unit' => $this->unit ? ['id' => $this->unit->id, 'kod' => $this->unit->kod] : null,
            'kuantiti' => $this->kuantiti,
            'dari' => $this->dari,
            'ke' => $this->ke,
            'catatan' => $this->catatan,
            'pinjamanId' => $this->pinjaman_id,
            'oleh' => $this->user ? ['id' => $this->user->id, 'name' => $this->user->name] : null,
            'masa' => $this->created_at->toIso8601String(),
        ];
    }
}
