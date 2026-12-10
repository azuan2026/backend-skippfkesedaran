<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $petunjuk_id
 * @property string|null $user_id
 * @property int $tahun
 * @property int $sasaran
 */
class SkuSasaran extends Model
{
    protected $table = 'sku_sasaran';

    protected $fillable = ['petunjuk_id', 'user_id', 'tahun', 'sasaran'];
}
