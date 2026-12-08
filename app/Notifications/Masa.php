<?php

namespace App\Notifications;

use Illuminate\Support\Carbon;

/** Format tarikh/masa dalam BM, waktu Malaysia. */
final class Masa
{
    private const BULAN = ['', 'Jan', 'Feb', 'Mac', 'Apr', 'Mei', 'Jun', 'Jul', 'Ogo', 'Sep', 'Okt', 'Nov', 'Dis'];

    public static function tarikh(Carbon $t): string
    {
        $l = $t->copy()->setTimezone('Asia/Kuala_Lumpur');

        return $l->day.' '.self::BULAN[$l->month].' '.$l->year;
    }

    public static function masa(Carbon $t): string
    {
        $l = $t->copy()->setTimezone('Asia/Kuala_Lumpur');

        return $l->format('g:i').($l->hour < 12 ? ' pagi' : ($l->hour < 19 ? ' petang' : ' malam'));
    }

    public static function julat(Carbon $mula, Carbon $tamat): string
    {
        $a = $mula->copy()->setTimezone('Asia/Kuala_Lumpur');
        $b = $tamat->copy()->setTimezone('Asia/Kuala_Lumpur');

        return $a->isSameDay($b)
            ? self::tarikh($a).', '.self::masa($a).' – '.self::masa($b)
            : self::tarikh($a).' '.self::masa($a).' – '.self::tarikh($b).' '.self::masa($b);
    }

    /** Tarikh sahaja (kolum DATE, tanpa zon masa). */
    public static function hari(Carbon $d): string
    {
        return $d->day.' '.self::BULAN[$d->month].' '.$d->year;
    }
}
