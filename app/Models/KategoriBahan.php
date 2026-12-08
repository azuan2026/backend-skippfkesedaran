<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Baca sahaja untuk relasi. Data rujukan diurus melalui RefItem.
 *
 * @property int $id
 * @property string $nama
 */
class KategoriBahan extends Model
{
    protected $table = 'kategori_bahan';

    /** @return array{id: int, nama: string} */
    public function brief(): array
    {
        return ['id' => $this->id, 'nama' => $this->nama];
    }
}
