<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Data rujukan ringkas. Jadual ditetapkan secara dinamik ikut jenis.
 *
 * @property int $id
 * @property string $nama
 * @property bool $aktif
 * @property int|null $daerah_id
 * @property string|null $alamat
 */
class RefItem extends Model
{
    /** Jenis (dalam URL) → nama jadual. */
    public const TYPES = [
        'jenis-event' => 'jenis_event',
        'daerah' => 'daerah',
        'lokasi' => 'lokasi',
        'kategori-bahan' => 'kategori_bahan',
        'kategori-inventori' => 'kategori_inventori',
    ];

    protected $fillable = ['nama', 'aktif', 'daerah_id', 'alamat'];

    protected function casts(): array
    {
        return ['aktif' => 'boolean'];
    }

    /** @return Builder<RefItem> */
    public static function ofType(string $type): Builder
    {
        $model = (new self)->setTable(self::TYPES[$type]);

        return $model->newQuery();
    }

    public static function forType(string $type): self
    {
        return (new self)->setTable(self::TYPES[$type]);
    }

    /** @return array<string, mixed> */
    public function toApi(): array
    {
        $out = ['id' => $this->id, 'nama' => $this->nama, 'aktif' => $this->aktif];
        if ($this->getTable() === 'lokasi') {
            $out['daerahId'] = $this->daerah_id;
            $out['alamat'] = $this->alamat;
        }

        return $out;
    }
}
