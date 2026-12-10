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
        $this->skuCadangan();
    }

    /** Petunjuk SKU cadangan PRD §4.6 (sasaran tidak diisi — ditetapkan Penyelaras bila SKU rasmi muktamad). */
    private function skuCadangan(): void
    {
        $cawangan = (string) config('auth.default_cawangan_id');
        if (DB::table('sku_petunjuk')->where('cawangan_id', $cawangan)->exists()) {
            return;
        }
        $jenis = DB::table('jenis_event')->pluck('id', 'nama');
        $rows = [
            ['SKU-01', 'Bil. event dikendalikan (sebagai PIC)', 'event_pic', null],
            ['SKU-02', 'Bil. event disertai', 'event_terlibat', null],
            ['SKU-03', 'Bil. pameran', 'event_terlibat', $jenis['Pameran'] ?? null],
            ['SKU-04', 'Bil. ceramah', 'event_terlibat', $jenis['Ceramah'] ?? null],
            ['SKU-05', 'Bil. dialog', 'event_terlibat', $jenis['Dialog'] ?? null],
            ['SKU-06', 'Bil. bahan kesedaran dihasilkan', 'bahan_dihasilkan', null],
            ['SKU-07', 'Bil. peserta dicapai', 'peserta_pic', null],
        ];
        $now = now();
        foreach ($rows as $i => [$kod, $nama, $formula, $jenisId]) {
            DB::table('sku_petunjuk')->insert([
                'cawangan_id' => $cawangan, 'kod' => $kod, 'nama' => $nama, 'formula' => $formula,
                'jenis_event_id' => $jenisId, 'susunan' => $i + 1, 'aktif' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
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
