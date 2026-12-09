<?php

namespace App\Models;

use App\Enums\FormulaSku;
use App\Enums\JenisBahan;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $cawangan_id
 * @property string $kod
 * @property string $nama
 * @property FormulaSku $formula
 * @property int|null $jenis_event_id
 * @property JenisBahan|null $jenis_bahan
 * @property int $susunan
 * @property bool $aktif
 */
class SkuPetunjuk extends Model
{
    protected $table = 'sku_petunjuk';

    protected $fillable = ['cawangan_id', 'kod', 'nama', 'formula', 'jenis_event_id', 'jenis_bahan', 'susunan', 'aktif'];

    protected function casts(): array
    {
        return ['formula' => FormulaSku::class, 'jenis_bahan' => JenisBahan::class, 'aktif' => 'boolean'];
    }

    /** @return BelongsTo<JenisEvent, $this> */
    public function jenisEvent(): BelongsTo
    {
        return $this->belongsTo(JenisEvent::class);
    }

    /** @return HasMany<SkuSasaran, $this> */
    public function sasaran(): HasMany
    {
        return $this->hasMany(SkuSasaran::class, 'petunjuk_id');
    }

    /** Penerangan cara kiraan, termasuk penapis jenis. */
    public function keterangan(): string
    {
        $s = $this->formula->label();
        if ($this->formula->forEvent() && $this->jenisEvent) {
            $s .= " — jenis {$this->jenisEvent->nama}";
        }
        if ($this->formula === FormulaSku::BahanDihasilkan && $this->jenis_bahan) {
            $s .= " — jenis {$this->jenis_bahan->value}";
        }

        return $s;
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'kod' => $this->kod,
            'nama' => $this->nama,
            'formula' => $this->formula->value,
            'jenisEventId' => $this->jenis_event_id,
            'jenisBahan' => $this->jenis_bahan?->value,
            'keterangan' => $this->keterangan(),
            'susunan' => $this->susunan,
            'aktif' => $this->aktif,
        ];
    }
}
