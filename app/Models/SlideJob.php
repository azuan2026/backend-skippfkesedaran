<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $cawangan_id
 * @property string $user_id
 * @property string $tajuk
 * @property array{mod: string, eventIds?: list<string>, dari?: string, hingga?: string, bahanIds?: list<string>|null, video?: bool, statistik?: bool} $parameter
 * @property string $status menunggu | diproses | siap | gagal
 * @property string|null $ralat
 * @property string|null $output_key
 * @property int|null $saiz
 * @property int|null $bilangan_slide
 * @property int|null $tempoh_ms
 * @property Carbon|null $selesai_pada
 * @property Carbon $created_at
 */
class SlideJob extends Model
{
    use HasUlids;

    protected $table = 'slide_jobs';

    protected $fillable = ['cawangan_id', 'user_id', 'tajuk', 'parameter', 'status', 'ralat', 'output_key', 'saiz', 'bilangan_slide', 'tempoh_ms', 'selesai_pada'];

    protected function casts(): array
    {
        return ['parameter' => 'array', 'selesai_pada' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $p = $this->parameter;

        return [
            'id' => $this->id,
            'tajuk' => $this->tajuk,
            'status' => $this->status,
            'ralat' => $this->ralat,
            'mod' => $p['mod'],
            'bilanganEvent' => count($p['eventIds'] ?? []),
            'dari' => $p['dari'] ?? null,
            'hingga' => $p['hingga'] ?? null,
            'saiz' => $this->saiz,
            'bilanganSlide' => $this->bilangan_slide,
            'tempohMs' => $this->tempoh_ms,
            'createdAt' => $this->created_at->toIso8601String(),
            'selesaiPada' => $this->selesai_pada?->toIso8601String(),
        ];
    }
}
