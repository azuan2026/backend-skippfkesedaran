<?php

namespace App\Enums;

enum UnitStatus: string
{
    case DalamStor = 'dalam_stor';
    case Dipinjam = 'dipinjam';
    case Penyelenggaraan = 'penyelenggaraan';
    case Hilang = 'hilang';
    case Dilupus = 'dilupus';

    /**
     * Status yang boleh ditetapkan secara manual oleh Pengurus Stor (Dipinjam hanya melalui pinjaman).
     *
     * @return list<self>
     */
    public static function manual(): array
    {
        return [self::DalamStor, self::Penyelenggaraan, self::Hilang, self::Dilupus];
    }
}
