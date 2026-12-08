<?php

namespace App\Enums;

/**
 * Cadangan → Diluluskan → Selesai (bila laporan dihantar).
 * Cadangan → Ditolak (+sebab) → disunting semula → Cadangan.
 * Cadangan/Diluluskan → Dibatalkan (+sebab).
 */
enum EventStatus: string
{
    case Cadangan = 'cadangan';
    case Diluluskan = 'diluluskan';
    case Ditolak = 'ditolak';
    case Selesai = 'selesai';
    case Dibatalkan = 'dibatalkan';

    /**
     * Status yang boleh dilihat semua pegawai aktif.
     *
     * @return list<self>
     */
    public static function public(): array
    {
        return [self::Diluluskan, self::Selesai, self::Dibatalkan];
    }

    /**
     * Status yang mengikat masa pegawai (diambil kira dalam semakan pertindihan).
     *
     * @return list<self>
     */
    public static function scheduled(): array
    {
        return [self::Cadangan, self::Diluluskan];
    }
}
