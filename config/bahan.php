<?php

/*
| Repositori Bahan Kesedaran (Fasa 1).
| Fail disimpan dalam object storage S3-compatible (R2 / MinIO), private. Pelayar upload & muat turun
| terus ke storage melalui presigned URL. Backend tidak menghidangkan fail kecuali ZIP ikut event.
*/

$mb = 1024 * 1024;

return [
    // Disk Laravel (config/filesystems.php) untuk fail bahan.
    'disk' => env('BAHAN_DISK', 's3'),

    // Endpoint yang dilihat pelayar untuk presigned URL. Kosong = sama dengan AWS_ENDPOINT.
    // Dev: backend sambung ke http://minio:9000, pelayar ke http://localhost:9000.
    'public_endpoint' => env('AWS_PUBLIC_ENDPOINT'),

    // Had saiz (MB) ikut jenis bahan.
    'had_saiz' => [
        'poster' => (int) env('BAHAN_HAD_POSTER_MB', 25) * $mb,
        'gambar' => (int) env('BAHAN_HAD_GAMBAR_MB', 25) * $mb,
        'video' => (int) env('BAHAN_HAD_VIDEO_MB', 2048) * $mb,
        'dokumen' => (int) env('BAHAN_HAD_DOKUMEN_MB', 50) * $mb,
    ],

    // MIME dibenarkan ikut jenis → sambungan fail.
    'mime' => [
        'poster' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'],
        'gambar' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic', 'image/heif' => 'heif'],
        'video' => ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'video/x-matroska' => 'mkv', 'video/3gpp' => '3gp'],
        'dokumen' => ['application/pdf' => 'pdf'],
    ],

    // Saiz setiap bahagian multipart. Fail lebih kecil dimuat naik sekali gus.
    // Semua bahagian (kecuali terakhir) mesti sama saiz (syarat R2).
    'saiz_bahagian' => (int) env('BAHAN_SAIZ_BAHAGIAN_MB', 16) * $mb,

    // Tempoh sah presigned URL (minit).
    'tempoh_url_upload' => 60,
    'tempoh_url_lihat' => 60,

    // Queue untuk thumbnail / poster frame / preview video (tugas panjang, worker berasingan).
    'queue_connection' => env('BAHAN_QUEUE_CONNECTION', 'database-media'),

    // Jana preview video 720p H.264 bila video asal tak sesuai distrim (HEVC, > 720p, saiz besar).
    'video_preview' => (bool) env('BAHAN_VIDEO_PREVIEW', true),
    'preview_jika_melebihi' => 80 * $mb,

    // Draf yang upload-nya tak siap dibuang selepas tempoh ini (jam).
    'draf_luput_jam' => 72,

    // Had jumlah storan dalam GB (bucket fail + bucket backup). 0 = tiada had.
    // Production: 9.5 supaya jumlah akaun R2 kekal bawah had percuma 10 GB.
    'kuota_gb' => (float) env('STORAN_KUOTA_GB', 0),
    'backup_bucket' => env('BACKUP_BUCKET'),

    // Fail slide (.pptx) dijana dibuang selepas tempoh ini (boleh dijana semula)
    'slide_simpan_hari' => (int) env('SLIDE_SIMPAN_HARI', 30),
];
