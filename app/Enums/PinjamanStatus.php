<?php

namespace App\Enums;

enum PinjamanStatus: string
{
    case Dimohon = 'dimohon';
    case Diluluskan = 'diluluskan';
    case Ditolak = 'ditolak';
    case Dikeluarkan = 'dikeluarkan';
    case Lewat = 'lewat';
    case Dipulangkan = 'dipulangkan';
    case Dibatalkan = 'dibatalkan';

    /**
     * Status yang menempah item (mengurangkan ketersediaan).
     *
     * @return list<self>
     */
    public static function reserving(): array
    {
        return [self::Diluluskan, self::Dikeluarkan, self::Lewat];
    }

    /**
     * Barang sedang di luar stor.
     *
     * @return list<self>
     */
    public static function out(): array
    {
        return [self::Dikeluarkan, self::Lewat];
    }

    /**
     * @param  list<self>  $statuses
     * @return list<string>
     */
    public static function values(array $statuses): array
    {
        return array_map(fn (self $s) => $s->value, $statuses);
    }
}
