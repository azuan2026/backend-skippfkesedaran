<?php

namespace App\Models;

use App\Enums\KategoriTemplat;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Templat dokumen (kertas kerja, surat, borang).
 *
 * @property string $id
 * @property string $cawangan_id
 * @property string $tajuk
 * @property KategoriTemplat $kategori
 * @property string|null $keterangan
 * @property int $versi
 * @property int $muat_turun
 * @property string $dicipta_oleh
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read TemplatVersi|null $semasa
 * @property-read Collection<int, TemplatVersi> $semuaVersi
 */
class Templat extends Model
{
    use HasUlids, SoftDeletes;

    protected $table = 'templat';

    protected $fillable = ['cawangan_id', 'tajuk', 'kategori', 'keterangan', 'versi', 'muat_turun', 'dicipta_oleh'];

    protected function casts(): array
    {
        return ['kategori' => KategoriTemplat::class, 'versi' => 'integer', 'muat_turun' => 'integer'];
    }

    /**
     * Versi terkini.
     *
     * @return HasOne<TemplatVersi, $this>
     */
    public function semasa(): HasOne
    {
        return $this->hasOne(TemplatVersi::class)->latestOfMany('versi');
    }

    /** @return HasMany<TemplatVersi, $this> */
    public function semuaVersi(): HasMany
    {
        return $this->hasMany(TemplatVersi::class)->orderByDesc('versi');
    }

    public static function canManage(User $user): bool
    {
        return Event::isApprover($user);
    }

    /** @return array<string, mixed> */
    public function toApi(User $viewer, bool $detail = false): array
    {
        $out = [
            'id' => $this->id,
            'tajuk' => $this->tajuk,
            'kategori' => $this->kategori->value,
            'keterangan' => $this->keterangan,
            'versi' => $this->versi,
            'muatTurun' => $this->muat_turun,
            'fail' => $this->semasa?->toApi(),
            'dikemaskini' => $this->updated_at->toIso8601String(),
        ];

        return $detail ? $out + [
            'sejarahVersi' => $this->semuaVersi->map->toApi()->values()->all(),
            'kebenaran' => ['urus' => self::canManage($viewer)],
        ] : $out;
    }
}
