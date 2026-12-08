<?php

namespace App\Models;

use App\Enums\UnitStatus;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $item_id
 * @property string $kod
 * @property UnitStatus $status
 * @property string|null $catatan
 * @property Carbon $updated_at
 * @property-read InventoriItem $item
 */
class InventoriUnit extends Model
{
    use HasUlids;

    protected $table = 'inventori_unit';

    protected $fillable = ['item_id', 'kod', 'status', 'catatan'];

    protected function casts(): array
    {
        return ['status' => UnitStatus::class];
    }

    /** @return BelongsTo<InventoriItem, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoriItem::class, 'item_id');
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'kod' => $this->kod,
            'status' => $this->status->value,
            'catatan' => $this->catatan,
            'dikemaskini' => $this->updated_at->toIso8601String(),
        ];
    }
}
