<?php

namespace App\Enums;

enum JenisItem: string
{
    /** Setiap unit ada kod & QR sendiri (cth. TV, khemah, rak). */
    case Berunit = 'berunit';
    /** Kuantiti sahaja (cth. risalah, beg kertas). */
    case Pukal = 'pukal';
}
