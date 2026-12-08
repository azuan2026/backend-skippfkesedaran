<?php

return [
    'had_mb' => (int) env('TEMPLAT_HAD_MB', 25),

    // Sambungan dibenarkan → jenis MIME yang disimpan.
    'jenis_fail' => [
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'doc' => 'application/msword',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls' => 'application/vnd.ms-excel',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pdf' => 'application/pdf',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'rtf' => 'application/rtf',
        'txt' => 'text/plain',
    ],

    // Kandungan sebenar (finfo) mesti sepadan keluarga sambungan — elak fail boleh laku dinamakan .docx.
    'keluarga' => [
        'zip' => ['application/zip', 'application/x-zip', 'application/octet-stream',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.spreadsheet'],
        'ole' => ['application/msword', 'application/vnd.ms-excel', 'application/vnd.ms-powerpoint',
            'application/vnd.ms-office', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'pdf' => ['application/pdf'],
        'teks' => ['text/plain', 'text/rtf', 'application/rtf'],
    ],
    'keluarga_ikut_sambungan' => [
        'docx' => 'zip', 'xlsx' => 'zip', 'pptx' => 'zip', 'odt' => 'zip', 'ods' => 'zip',
        'doc' => 'ole', 'xls' => 'ole', 'ppt' => 'ole', 'pdf' => 'pdf', 'rtf' => 'teks', 'txt' => 'teks',
    ],
];
