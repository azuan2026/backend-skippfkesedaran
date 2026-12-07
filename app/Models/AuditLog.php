<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Rekod audit: append-only (tidak boleh dikemas kini atau dipadam melalui model).
 *
 * @property int $id
 * @property string|null $user_id
 * @property string $tindakan
 * @property string $entiti
 * @property string|null $entiti_id
 * @property array<string, mixed>|null $data
 * @property string|null $ip
 * @property Carbon $created_at
 */
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'tindakan', 'entiti', 'entiti_id', 'data', 'ip'];

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit log tidak boleh diubah.'));
        static::deleting(fn () => throw new LogicException('Audit log tidak boleh dipadam.'));
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @param array<string, mixed>|null $data */
    public static function record(
        ?string $userId,
        string $tindakan,
        string $entiti,
        string|int|null $entitiId = null,
        ?array $data = null,
        ?Request $request = null,
    ): self {
        return self::create([
            'user_id' => $userId,
            'tindakan' => $tindakan,
            'entiti' => $entiti,
            'entiti_id' => $entitiId === null ? null : (string) $entitiId,
            'data' => $data,
            'ip' => ($request ?? request())->ip(),
        ]);
    }
}
