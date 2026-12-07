<?php

namespace App\Enums;

enum UserStatus: string
{
    case Menunggu = 'menunggu';
    case Aktif = 'aktif';
    case Nyahaktif = 'nyahaktif';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
