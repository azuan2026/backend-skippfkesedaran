<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $cawangan_id
 * @property string $warna_utama
 * @property string $warna_aksen
 * @property string $organisasi
 * @property string|null $logo_key
 */
class SlideTema extends Model
{
    protected $table = 'slide_tema';

    protected $primaryKey = 'cawangan_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['cawangan_id', 'warna_utama', 'warna_aksen', 'organisasi', 'logo_key', 'dikemaskini_oleh'];

    public static function untuk(string $cawangan): self
    {
        return self::firstOrNew(['cawangan_id' => $cawangan]);
    }

    /** @return array<string, mixed> */
    public function toApi(?string $logoUrl): array
    {
        return [
            'warnaUtama' => $this->warna_utama ?? '#0D3B36',
            'warnaAksen' => $this->warna_aksen ?? '#0F7B5A',
            'organisasi' => $this->organisasi ?? 'Cawangan Penguatkuasaan Farmasi Pahang',
            'logoUrl' => $logoUrl,
        ];
    }
}
