<?php

namespace App\Enums;

/**
 * Draf (upload belum siap) → Menunggu → Diluluskan.
 * Menunggu → Ditolak (+sebab) → disunting semula → Menunggu.
 * Hanya Diluluskan dilihat semua pegawai.
 */
enum BahanStatus: string
{
    case Draf = 'draf';
    case Menunggu = 'menunggu';
    case Diluluskan = 'diluluskan';
    case Ditolak = 'ditolak';
}
