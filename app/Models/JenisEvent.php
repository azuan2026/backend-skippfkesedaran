<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Baca sahaja untuk relasi. Data rujukan diurus melalui RefItem.
 *
 * @property int $id
 * @property string $nama
 */
class JenisEvent extends Model
{
    protected $table = 'jenis_event';

    /** @return array{id: int, nama: string} */
    public function brief(): array
    {
        return ['id' => $this->id, 'nama' => $this->nama];
    }
}
