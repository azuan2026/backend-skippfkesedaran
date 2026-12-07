<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $nama
 * @property string $negeri
 */
class Cawangan extends Model
{
    protected $table = 'cawangan';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'nama', 'negeri'];
}
