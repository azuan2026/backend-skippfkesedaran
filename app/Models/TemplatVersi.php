<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $templat_id
 * @property int $versi
 * @property string $storage_key
 * @property string $nama_fail
 * @property string $mime
 * @property int $saiz
 * @property string|null $catatan
 * @property string $user_id
 * @property Carbon $created_at
 * @property-read User $user
 */
class TemplatVersi extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'templat_versi';

    protected $fillable = ['templat_id', 'versi', 'storage_key', 'nama_fail', 'mime', 'saiz', 'catatan', 'user_id'];

    protected function casts(): array
    {
        return ['versi' => 'integer', 'saiz' => 'integer'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->nama_fail, PATHINFO_EXTENSION));
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'versi' => $this->versi,
            'namaFail' => $this->nama_fail,
            'format' => $this->extension(),
            'saiz' => $this->saiz,
            'catatan' => $this->catatan,
            'oleh' => ['id' => $this->user->id, 'name' => $this->user->name],
            'masa' => $this->created_at->toIso8601String(),
        ];
    }
}
