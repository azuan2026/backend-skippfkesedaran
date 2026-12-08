<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $event_id
 * @property int $peserta_sebenar
 * @property string $ringkasan
 * @property string|null $isu
 * @property string $dihantar_oleh
 * @property Carbon $created_at
 */
class EventLaporan extends Model
{
    protected $table = 'event_laporan';

    protected $primaryKey = 'event_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['event_id', 'peserta_sebenar', 'ringkasan', 'isu', 'dihantar_oleh'];

    /** @return BelongsTo<User, $this> */
    public function penghantar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dihantar_oleh');
    }
}
