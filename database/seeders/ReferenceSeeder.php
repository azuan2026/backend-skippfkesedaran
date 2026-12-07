<?php

namespace Database\Seeders;

use App\Models\Cawangan;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/** Data asas. Boleh dijalankan berulang kali dengan selamat. */
class ReferenceSeeder extends Seeder
{
    public const DAERAH_PAHANG = [
        'Bentong', 'Bera', 'Cameron Highlands', 'Jerantut', 'Kuantan', 'Lipis',
        'Maran', 'Pekan', 'Raub', 'Rompin', 'Temerloh',
    ];

    public function run(): void
    {
        Cawangan::firstOrCreate(
            ['id' => config('auth.default_cawangan_id')],
            ['nama' => 'Cawangan Penguatkuasaan Farmasi Pahang', 'negeri' => 'Pahang'],
        );

        $this->fillIfEmpty('daerah', self::DAERAH_PAHANG);
        $this->fillIfEmpty('jenis_event', ['Pameran', 'Ceramah', 'Dialog', 'Lain-lain']);
        $this->fillIfEmpty('kategori_bahan', [
            'Ubat Tidak Berdaftar', 'Iklan Ubat', 'Kosmetik', 'Penggunaan Ubat Secara Berhemat', 'Am',
        ]);
        $this->fillIfEmpty('kategori_inventori', [
            'Banner / Bunting', 'Rak & Perabot', 'Elektronik (TV/Skrin)', 'Khemah', 'Risalah & Cetakan', 'Lain-lain',
        ]);
    }

    /** @param list<string> $names */
    private function fillIfEmpty(string $table, array $names): void
    {
        if (DB::table($table)->exists()) {
            return;
        }
        $now = now();
        DB::table($table)->insert(array_map(
            fn ($nama) => ['nama' => $nama, 'aktif' => true, 'created_at' => $now, 'updated_at' => $now],
            $names,
        ));
    }
}
