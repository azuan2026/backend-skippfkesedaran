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

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create(['name' => 'Penyelaras']);
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Siti']);
    $jenis = DB::table('jenis_event')->pluck('id', 'nama');
    $this->jenis = $jenis;

    // Event: masa dalam waktu Malaysia; laporan peserta pilihan
    $this->event = function (string $jenisNama, string $mulaMyt, User $pic, array $pegawai = [], EventStatus $status = EventStatus::Selesai, ?int $peserta = null) use ($jenis) {
        $mula = Carbon::parse($mulaMyt, 'Asia/Kuala_Lumpur')->utc();
        $e = Event::create([
            'cawangan_id' => 'cpf-pahang', 'nama' => "{$jenisNama} {$mulaMyt}", 'jenis_event_id' => $jenis[$jenisNama],
            'mula' => $mula, 'tamat' => $mula->copy()->addHours(3),
            'daerah_id' => DB::table('daerah')->value('id'), 'tempat' => 'Dewan',
            'status' => $status, 'pic_id' => $pic->id, 'dicipta_oleh' => $pic->id,
        ]);
        $e->pegawai()->attach(array_map(fn (User $u) => $u->id, $pegawai));
        if ($peserta !== null) {
            DB::table('event_laporan')->insert([
                'event_id' => $e->id, 'peserta_sebenar' => $peserta, 'ringkasan' => 'ok',
                'dihantar_oleh' => $pic->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $e;
    };
    $this->bahan = fn (User $u, string $jenis, BahanStatus $status, string $tarikh = '2026-05-10') => Bahan::create([
        'cawangan_id' => 'cpf-pahang', 'tajuk' => 'Bahan', 'jenis' => $jenis, 'tarikh' => $tarikh,
        'daerah_id' => DB::table('daerah')->value('id'), 'status' => $status,
        'storage_key' => 'k', 'nama_fail' => 'a.jpg', 'mime' => 'image/jpeg', 'saiz' => 10,
        'media_status' => 'siap', 'dimuat_naik_oleh' => $u->id, 'dihantar_pada' => now(),
    ]);

    $this->kod = fn (array $rows) => collect($rows)->mapWithKeys(fn ($r) => [
        DB::table('sku_petunjuk')->where('id', $r['petunjukId'])->value('kod') => $r,
    ]);
});

it('kiraan automatik sepadan dengan kiraan manual (rekod disahkan sahaja, ikut zon waktu Malaysia)', function () {
    ($this->event)('Pameran', '2026-03-10 09:00', $this->ali, [$this->siti], peserta: 120);
    ($this->event)('Ceramah', '2026-12-31 23:30', $this->siti, [$this->ali], peserta: 40);     // masih 2026 (MYT)
    ($this->event)('Pameran', '2026-06-01 09:00', $this->ali, [$this->ali], peserta: 60);      // PIC juga tersenarai: dikira sekali
    ($this->event)('Pameran', '2026-07-01 09:00', $this->ali, status: EventStatus::Diluluskan); // belum Selesai
    ($this->event)('Dialog', '2026-08-01 09:00', $this->ali, status: EventStatus::Dibatalkan);
    ($this->event)('Dialog', '2027-01-01 00:30', $this->ali, peserta: 99);                       // 2027 (MYT), walaupun UTC masih 2026
    ($this->bahan)($this->ali, 'poster', BahanStatus::Diluluskan);
    ($this->bahan)($this->ali, 'gambar', BahanStatus::Diluluskan, '2026-11-02');
    ($this->bahan)($this->ali, 'gambar', BahanStatus::Menunggu);
    ($this->bahan)($this->ali, 'gambar', BahanStatus::Diluluskan)->delete();                  // dipadam
    ($this->bahan)($this->ali, 'video', BahanStatus::Diluluskan, '2025-12-31');               // tahun lain
    ($this->bahan)($this->siti, 'video', BahanStatus::Diluluskan);

    $ali = ($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2026')->assertOk()->json('data'));
    expect($ali->map(fn ($r) => $r['pencapaian'])->all())->toBe([
        'SKU-01' => 2, 'SKU-02' => 3, 'SKU-03' => 2, 'SKU-04' => 1, 'SKU-05' => 0, 'SKU-06' => 2, 'SKU-07' => 180,
    ]);
    expect($ali['SKU-02']['bulanan'])->toBe([0, 0, 1, 0, 0, 1, 0, 0, 0, 0, 0, 1]);
    expect($ali['SKU-06']['bulanan'][4])->toBe(1);
    expect($ali['SKU-01']['sasaran'])->toBeNull();

    $siti = ($this->kod)($this->actingAs($this->siti)->getJson('/api/sku?tahun=2026')->json('data'));
    expect($siti->map(fn ($r) => $r['pencapaian'])->all())->toBe([
        'SKU-01' => 1, 'SKU-02' => 2, 'SKU-03' => 1, 'SKU-04' => 1, 'SKU-05' => 0, 'SKU-06' => 1, 'SKU-07' => 40,
    ]);

    $tahun2027 = ($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2027')->json('data'));
    expect($tahun2027['SKU-05']['pencapaian'])->toBe(1);
    expect($tahun2027['SKU-07']['pencapaian'])->toBe(99);

    // Semua pegawai: angka sama
    $all = $this->actingAs($this->penyelaras)->getJson('/api/sku/semua?tahun=2026')->assertOk();
    $row = collect($all->json('pegawai'))->firstWhere('name', 'Ali');
    expect(($this->kod)($row['nilai'])->map(fn ($r) => $r['pencapaian'])->all())->toBe($ali->map(fn ($r) => $r['pencapaian'])->all());
});

it('sasaran lalai & khusus pegawai; peratus; padam khusus kembali ke lalai', function () {
    ($this->event)('Pameran', '2026-03-10 09:00', $this->ali);
    ($this->event)('Pameran', '2026-04-10 09:00', $this->ali);
    ($this->event)('Ceramah', '2026-04-11 09:00', $this->siti);
    $p1 = DB::table('sku_petunjuk')->where('kod', 'SKU-01')->value('id');

    $this->actingAs($this->penyelaras)->putJson('/api/sku/sasaran', ['tahun' => 2026, 'nilai' => [
        ['petunjukId' => $p1, 'userId' => null, 'sasaran' => 4],
        ['petunjukId' => $p1, 'userId' => $this->ali->id, 'sasaran' => 5],
    ]])->assertOk()->assertJsonPath("lalai.{$p1}", 4)->assertJsonPath("khusus.{$this->ali->id}.{$p1}", 5);
    // simpan semula: tiada pendua
    $this->actingAs($this->penyelaras)->putJson('/api/sku/sasaran', ['tahun' => 2026, 'nilai' => [['petunjukId' => $p1, 'userId' => null, 'sasaran' => 4]]])->assertOk();
    expect(DB::table('sku_sasaran')->count())->toBe(2);

    $ali = ($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2026')->json('data'));
    expect([$ali['SKU-01']['sasaran'], $ali['SKU-01']['peratus']])->toBe([5, 40]);
    $siti = ($this->kod)($this->actingAs($this->siti)->getJson('/api/sku?tahun=2026')->json('data'));
    expect([$siti['SKU-01']['sasaran'], $siti['SKU-01']['peratus']])->toBe([4, 25]);
    // Tahun lain tiada sasaran
    expect(($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2027')->json('data'))['SKU-01']['sasaran'])->toBeNull();

    $this->actingAs($this->penyelaras)->putJson('/api/sku/sasaran', ['tahun' => 2026, 'nilai' => [
        ['petunjukId' => $p1, 'userId' => $this->ali->id, 'sasaran' => null],
    ]])->assertOk();
    expect(($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2026')->json('data'))['SKU-01']['sasaran'])->toBe(4);

    $this->actingAs($this->penyelaras)->putJson('/api/sku/sasaran', ['tahun' => 2026, 'nilai' => [
        ['petunjukId' => $p1, 'userId' => 'bukan-pegawai', 'sasaran' => 1],
        ['petunjukId' => $p1, 'userId' => null, 'sasaran' => -1],
    ]])->assertUnprocessable()->assertJsonValidationErrors(['nilai.0.userId', 'nilai.1.sasaran']);
});

it('petunjuk boleh dikonfigurasi: tambah ikut jenis bahan, kod unik, nyahaktif', function () {
    ($this->bahan)($this->ali, 'poster', BahanStatus::Diluluskan);
    ($this->bahan)($this->ali, 'gambar', BahanStatus::Diluluskan);

    $res = $this->actingAs($this->penyelaras)->postJson('/api/sku/petunjuk', [
        'kod' => 'SKU-08', 'nama' => 'Bil. poster dihasilkan', 'formula' => 'bahan_dihasilkan', 'jenisBahan' => 'poster',
        'jenisEventId' => $this->jenis['Pameran'], // diabaikan untuk formula bahan
    ])->assertCreated()->assertJsonPath('data.jenisEventId', null)->assertJsonPath('data.susunan', 8);
    $id = $res->json('data.id');
    expect(($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2026')->json('data'))['SKU-08']['pencapaian'])->toBe(1);

    $this->actingAs($this->penyelaras)->postJson('/api/sku/petunjuk', ['kod' => 'SKU-08', 'nama' => 'x', 'formula' => 'event_pic'])
        ->assertUnprocessable()->assertJsonValidationErrors('kod');
    $this->actingAs($this->penyelaras)->postJson('/api/sku/petunjuk', ['kod' => 'X', 'nama' => 'x', 'formula' => 'manual'])
        ->assertUnprocessable()->assertJsonValidationErrors('formula');

    $this->actingAs($this->penyelaras)->putJson("/api/sku/petunjuk/{$id}", [
        'kod' => 'SKU-08', 'nama' => 'Bil. poster dihasilkan', 'formula' => 'bahan_dihasilkan', 'jenisBahan' => 'poster', 'aktif' => false,
    ])->assertOk()->assertJsonPath('data.aktif', false);
    expect(($this->kod)($this->actingAs($this->ali)->getJson('/api/sku?tahun=2026')->json('data'))->has('SKU-08'))->toBeFalse();
    // senarai urus masih memaparkan petunjuk tidak aktif
    expect(collect($this->actingAs($this->penyelaras)->getJson('/api/sku/petunjuk')->json('data'))->pluck('kod'))->toContain('SKU-08');
});

it('akses: pegawai hanya SKU sendiri; penyelaras boleh lihat sesiapa', function () {
    $this->actingAs($this->ali)->getJson('/api/sku')->assertOk()
        ->assertJsonPath('pegawai.name', 'Ali')->assertJsonPath('kebenaran.semua', false)
        ->assertJsonPath('tahun', now('Asia/Kuala_Lumpur')->year);
    $this->actingAs($this->ali)->getJson("/api/sku?userId={$this->siti->id}")->assertForbidden();
    foreach (['/api/sku/semua', '/api/sku/petunjuk', '/api/sku/sasaran'] as $url) {
        $this->actingAs($this->ali)->getJson($url)->assertForbidden();
    }
    $this->actingAs($this->ali)->putJson('/api/sku/sasaran', ['tahun' => 2026, 'nilai' => []])->assertForbidden();

    $this->actingAs($this->penyelaras)->getJson("/api/sku?userId={$this->siti->id}")->assertOk()->assertJsonPath('pegawai.name', 'Siti');
    $this->actingAs($this->penyelaras)->getJson('/api/sku?userId=01XXXXXXXXXXXXXXXXXXXXXXXX')->assertNotFound();
});
