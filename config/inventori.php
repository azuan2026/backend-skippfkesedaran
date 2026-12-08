<?php

/*
| Inventori stor (Fasa 2).
*/

return [
    // Awalan kod item (INV-0001). Unit: INV-0001-01.
    'kod_prefix' => env('INVENTORI_KOD_PREFIX', 'INV'),

    // Gambar item: diproses serta-merta (GD), disimpan dalam bucket bahan di bawah inventori/.
    'gambar_had_mb' => (int) env('INVENTORI_GAMBAR_HAD_MB', 10),
    'gambar_mime' => ['image/jpeg', 'image/png', 'image/webp'],
    'gambar_max_px' => 1600,
    'thumbnail_max_px' => 480,

    // Had import & tambah unit sekali gus.
    'import_max_baris' => 1000,
    'max_unit_sekali' => 200,
];
