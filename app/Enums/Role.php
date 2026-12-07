<?php

namespace App\Enums;

enum Role: string
{
    case Superadmin = 'superadmin';
    case Penyelaras = 'penyelaras';
    case PengurusStor = 'pengurus_stor';
    case Pegawai = 'pegawai';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
