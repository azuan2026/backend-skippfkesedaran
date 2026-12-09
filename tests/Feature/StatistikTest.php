<?php

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Enums\Role;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create(['name' => 'Penyelaras']);
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->jenis = DB::table('jenis_event')->pluck('id', 'nama');
    $this->daerah = DB::table('daerah')->pluck('id', 'nama');

    $this->event = function (string $jenis, string $daerah, string $mulaMyt, ?int $peserta, EventStatus $status = EventStatus::Selesai) {
        $mula = Carbon::parse($mulaMyt, 'Asia/Kuala_Lumpur')->utc();
        $e = Event::create([
            'cawangan_id' => 'cpf-pahang', 'nama' => "{$jenis} {$mulaMyt}", 'jenis_event_id' => $this->jenis[$jenis],
            'mula' => $mula, 'tamat' => $mula->copy()->addHours(3), 'daerah_id' => $this->daerah[$daerah], 'tempat' => 'Dewan',
            'status' => $status, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
        ]);
        if ($peserta !== null) {
            DB::table('event_laporan')->insert(['event_id' => $e->id, 'peserta_sebenar' => $peserta, 'ringkasan' => 'ok', 'dihantar_oleh' => $this->ali->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $e;
    };
    $this->bahan = fn (string $jenis, string $tarikh, BahanStatus $status = BahanStatus::Diluluskan, string $tajuk = 'Bahan') => Bahan::create([
        'cawangan_id' => 'cpf-pahang', 'tajuk' => $tajuk, 'jenis' => $jenis, 'tarikh' => $tarikh,
        'daerah_id' => $this->daerah['Kuantan'], 'status' => $status, 'storage_key' => 'k', 'nama_fail' => 'a.jpg',
        'mime' => 'image/jpeg', 'saiz' => 10, 'media_status' => 'siap', 'dimuat_naik_oleh' => $this->ali->id, 'dihantar_pada' => now(),
    ]);
});

function bacaXlsx(string $path): array
{
    $reader = new Reader;
    $reader->open($path);
    $out = [];
    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $out[$sheet->getName()][] = $row->toArray();
        }
    }
    $reader->close();

    return $out;
}

it('statistik ikut julat tarikh & eksport Excel sepadan dengan paparan', function () {
    ($this->event)('Pameran', 'Kuantan', '2026-01-15 09:00', 100);
    ($this->event)('Pameran', 'Temerloh', '2026-03-02 09:00', 50);
    ($this->event)('Ceramah', 'Kuantan', '2026-03-31 23:30', 30);    // 31 Mac MYT — masuk Mac
    ($this->event)('Dialog', 'Kuantan', '2026-04-01 09:00', 999);    // luar julat
    ($this->event)('Ceramah', 'Kuantan', '2026-02-01 09:00', null, EventStatus::Diluluskan); // belum lapor
    ($this->event)('Ceramah', 'Kuantan', '2026-02-02 09:00', null, EventStatus::Dibatalkan);
    $poster = ($this->bahan)('poster', '2026-02-10', tajuk: 'Poster Ubat Palsu');
    $video = ($this->bahan)('video', '2026-03-10', tajuk: 'Video Iklan');
    ($this->bahan)('poster', '2026-02-11', BahanStatus::Menunggu);
    ($this->bahan)('poster', '2026-05-01');                                // luar julat
    $akses = fn ($b, $jenis, $pada) => DB::table('bahan_akses')->insert(['bahan_id' => $b->id, 'user_id' => $this->ali->id, 'jenis' => $jenis, 'created_at' => Carbon::parse($pada, 'Asia/Kuala_Lumpur')->utc()]);
    $akses($poster, 'muat_turun', '2026-02-12 10:00');
    $akses($poster, 'muat_turun', '2026-02-13 10:00');
    $akses($poster, 'paparan', '2026-02-13 10:00');                        // bukan muat turun
    $akses($video, 'zip', '2026-03-12 10:00');
    $akses($video, 'muat_turun', '2026-04-02 10:00');                       // luar julat

    $res = $this->actingAs($this->penyelaras)->getJson('/api/statistik?dari=2026-01-01&hingga=2026-03-31')->assertOk();
    $d = $res->json('data');
    expect($d['ringkasan'])->toBe([
        'eventSelesai' => 3, 'eventBelumLapor' => 1, 'peserta' => 180, 'bahanDiluluskan' => 2, 'muatTurun' => 3, 'pinjaman' => 0,
    ]);
    expect($d['eventIkutJenis'])->toBe([
        ['nama' => 'Pameran', 'n' => 2, 'peserta' => 150],
        ['nama' => 'Ceramah', 'n' => 1, 'peserta' => 30],
    ]);
    expect($d['eventIkutBulan'])->toBe([
        ['bulan' => '2026-01', 'n' => 1, 'peserta' => 100],
        ['bulan' => '2026-02', 'n' => 0, 'peserta' => 0],
        ['bulan' => '2026-03', 'n' => 2, 'peserta' => 80],
    ]);
    expect(collect($d['eventIkutDaerah'])->pluck('n', 'nama')->all())->toBe(['Kuantan' => 2, 'Temerloh' => 1]);
    expect($d['bahanIkutJenis'])->toBe([['nama' => 'poster', 'n' => 1], ['nama' => 'video', 'n' => 1]]);
    expect(collect($d['bahanPopular'])->map(fn ($b) => [$b['nama'], $b['n']])->all())->toBe([['Poster Ubat Palsu', 2], ['Video Iklan', 1]]);

    // Eksport: angka sama
    $file = $this->actingAs($this->penyelaras)->get('/api/statistik/eksport?dari=2026-01-01&hingga=2026-03-31');
    $file->assertOk()->assertDownload('statistik-kesedaran-2026-01-01-hingga-2026-03-31.xlsx');
    $x = bacaXlsx($file->baseResponse->getFile()->getPathname());
    expect(array_keys($x))->toContain('Ringkasan', 'Event ikut jenis', 'Event ikut bulan', 'SKU 2026');
    $ringkasan = collect($x['Ringkasan'])->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);
    expect([$ringkasan['Event selesai (laporan dihantar)'], $ringkasan['Peserta dicapai'], $ringkasan['Muat turun bahan']])->toBe([3, 180, 3]);
    expect(array_slice($x['Event ikut jenis'], 1))->toBe(array_map(fn ($r) => [$r['nama'], $r['n'], $r['peserta']], $d['eventIkutJenis']));
    expect(array_slice($x['Event ikut bulan'], 1))->toBe(array_map(fn ($r) => [$r['bulan'], $r['n'], $r['peserta']], $d['eventIkutBulan']));
    $ali = collect($x['SKU 2026'])->first(fn ($r) => $r[0] === 'Ali');
    expect($ali[2])->toBe(4); // SKU-01 dikira bagi tahun penuh 2026 (termasuk Dialog April)
});

it('julat tidak sah & akses', function () {
    $this->actingAs($this->penyelaras)->getJson('/api/statistik?dari=2026-03-01&hingga=2026-01-01')->assertUnprocessable()->assertJsonValidationErrors('hingga');
    $this->actingAs($this->penyelaras)->getJson('/api/statistik?dari=2020-01-01&hingga=2026-01-01')->assertUnprocessable();
    $this->actingAs($this->penyelaras)->getJson('/api/statistik')->assertOk()
        ->assertJsonPath('data.julat.dari', now('Asia/Kuala_Lumpur')->startOfYear()->toDateString());
    $this->actingAs($this->ali)->getJson('/api/statistik')->assertForbidden();
    $this->actingAs($this->ali)->get('/api/statistik/eksport')->assertForbidden();
    $this->actingAs($this->ali)->get('/api/sku/eksport?tahun=2026')->assertForbidden();
    $this->actingAs($this->penyelaras)->get('/api/sku/eksport?tahun=2026')->assertOk()->assertDownload('sku-2026.xlsx');
});

it('eksport Excel: teks bermula "=" kekal teks, bukan formula', function () {
    ($this->event)('Pameran', 'Kuantan', '2026-01-15 09:00', 10);
    Bahan::query()->update(['tajuk' => '=HYPERLINK("http://contoh.invalid","klik")']);
    $b = ($this->bahan)('poster', '2026-01-10', tajuk: '=HYPERLINK("http://contoh.invalid","klik")');
    DB::table('bahan_akses')->insert(['bahan_id' => $b->id, 'user_id' => $this->ali->id, 'jenis' => 'muat_turun', 'created_at' => Carbon::parse('2026-01-11 10:00', 'Asia/Kuala_Lumpur')->utc()]);

    $res = $this->actingAs($this->penyelaras)->get('/api/statistik/eksport?dari=2026-01-01&hingga=2026-01-31')->assertOk();
    $path = $res->getFile()->getPathname();
    $zip = new ZipArchive;
    $zip->open($path);
    $xml = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (str_starts_with((string) $zip->getNameIndex($i), 'xl/worksheets/')) {
            $xml .= $zip->getFromIndex($i);
        }
    }
    $zip->close();
    expect($xml)->toContain('HYPERLINK')->not->toContain('<f>');
});
