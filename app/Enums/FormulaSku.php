<?php

namespace App\Enums;

/**
 * Cara petunjuk SKU dikira. Hanya rekod disahkan dikira: event Selesai, bahan Diluluskan.
 */
enum FormulaSku: string
{
    case EventPic = 'event_pic';           // event Selesai, pegawai = PIC
    case EventTerlibat = 'event_terlibat'; // event Selesai, pegawai = PIC atau pegawai bertugas
    case PesertaPic = 'peserta_pic';       // jumlah peserta sebenar (laporan) bagi event di mana pegawai = PIC
    case BahanDihasilkan = 'bahan_dihasilkan'; // bahan Diluluskan, pegawai = pemuat naik

    public function label(): string
    {
        return match ($this) {
            self::EventPic => 'Event Selesai sebagai PIC',
            self::EventTerlibat => 'Event Selesai disertai (PIC atau pegawai bertugas)',
            self::PesertaPic => 'Jumlah peserta sebenar (event sebagai PIC)',
            self::BahanDihasilkan => 'Bahan Diluluskan dimuat naik',
        };
    }

    public function forEvent(): bool
    {
        return $this !== self::BahanDihasilkan;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $f) => $f->value, self::cases());
    }
}
