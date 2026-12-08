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
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Siti']);

    $this->event = function (array $attr) {
        return Event::create(array_merge([
            'cawangan_id' => 'cpf-pahang', 'nama' => 'Event', 'jenis_event_id' => DB::table('jenis_event')->value('id'),
            'mula' => now()->addDays(2), 'tamat' => now()->addDays(2)->addHours(3),
            'daerah_id' => DB::table('daerah')->value('id'), 'tempat' => 'Dewan',
            'status' => EventStatus::Diluluskan, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
        ], $attr));
    };
    $this->bahan = function (array $attr) {
        $b = Bahan::create(array_merge([
            'cawangan_id' => 'cpf-pahang', 'tajuk' => 'Bahan', 'jenis' => 'gambar', 'tarikh' => '2026-12-01',
            'daerah_id' => DB::table('daerah')->value('id'), 'status' => BahanStatus::Menunggu,
            'storage_key' => 'k', 'nama_fail' => 'a.jpg', 'mime' => 'image/jpeg', 'saiz' => 10,
            'media_status' => 'siap', 'dimuat_naik_oleh' => $this->ali->id, 'dihantar_pada' => now(),
        ], $attr));

        return $b;
    };
});

it('pegawai: event akan datang, tugasan tertunggak dan bahan terbaru', function () {
    ($this->event)(['nama' => 'Akan datang (PIC)']);
    $siti = ($this->event)(['nama' => 'Siti terlibat', 'pic_id' => $this->siti->id, 'dicipta_oleh' => $this->siti->id]);
    $siti->pegawai()->attach($this->ali->id);
    ($this->event)(['nama' => 'Orang lain', 'pic_id' => $this->siti->id, 'dicipta_oleh' => $this->siti->id]);
    ($this->event)(['nama' => 'Perlu laporan', 'mula' => now()->subDays(2), 'tamat' => now()->subDays(2)->addHours(2)]);
    ($this->event)(['nama' => 'Ditolak', 'status' => EventStatus::Ditolak, 'sebab' => 'Tukar tarikh', 'disemak_pada' => now()]);
    ($this->bahan)(['tajuk' => 'Bahan ditolak', 'status' => BahanStatus::Ditolak, 'sebab' => 'Kabur', 'disemak_pada' => now()]);
    ($this->bahan)(['tajuk' => 'Draf', 'status' => BahanStatus::Draf, 'upload_id' => 'x']);
    ($this->bahan)(['tajuk' => 'Lulus', 'status' => BahanStatus::Diluluskan, 'disemak_pada' => now(), 'dimuat_naik_oleh' => $this->siti->id]);

    $res = $this->actingAs($this->ali)->getJson('/api/dashboard')->assertOk();
    expect(collect($res->json('data.eventAkanDatang'))->pluck('nama')->all())->toBe(['Akan datang (PIC)', 'Siti terlibat']);
    expect(collect($res->json('data.tugasan'))->map(fn ($t) => $t['jenis'].':'.($t['event']['nama'] ?? $t['bahan']['tajuk']))->all())
        ->toBe(['laporan:Perlu laporan', 'event_ditolak:Ditolak', 'bahan_ditolak:Bahan ditolak', 'upload_tak_siap:Draf']);
    expect(collect($res->json('data.bahanTerbaru'))->pluck('tajuk')->all())->toBe(['Lulus']);
    $res->assertJsonPath('data.penyelaras', null);

    // Siti tak nampak tugasan Ali
    $this->actingAs($this->siti)->getJson('/api/dashboard')->assertJsonCount(0, 'data.tugasan');
});

it('penyelaras: menunggu kelulusan, laporan lewat, event minggu ini', function () {
    Carbon::setTestNow('2026-12-09 02:00:00'); // Rabu 10:00 MYT
    ($this->event)(['nama' => 'Cadangan 1', 'status' => EventStatus::Cadangan]);
    ($this->event)(['nama' => 'Minggu ini', 'mula' => '2026-12-11 01:00:00', 'tamat' => '2026-12-11 05:00:00']);
    ($this->event)(['nama' => 'Minggu depan', 'mula' => '2026-12-15 01:00:00', 'tamat' => '2026-12-15 05:00:00']);
    ($this->event)(['nama' => 'Lewat lapor', 'mula' => '2026-12-08 01:00:00', 'tamat' => '2026-12-08 05:00:00']);
    ($this->bahan)(['tajuk' => 'Tunggu']);
    ($this->bahan)(['tajuk' => 'Draf', 'status' => BahanStatus::Draf]);

    $res = $this->actingAs($this->penyelaras)->getJson('/api/dashboard')->assertOk();
    $res->assertJsonPath('data.penyelaras.eventMenunggu.jumlah', 1)
        ->assertJsonPath('data.penyelaras.eventMenunggu.senarai.0.nama', 'Cadangan 1')
        ->assertJsonPath('data.penyelaras.bahanMenunggu.jumlah', 1)
        ->assertJsonPath('data.penyelaras.bahanMenunggu.senarai.0.tajuk', 'Tunggu')
        ->assertJsonPath('data.penyelaras.laporanLewat.jumlah', 1)
        ->assertJsonPath('data.penyelaras.laporanLewat.senarai.0.nama', 'Lewat lapor');
    expect(collect($res->json('data.penyelaras.eventMingguIni'))->pluck('nama')->all())->toBe(['Lewat lapor', 'Minggu ini']);
});

it('tanpa sesi → 401', function () {
    $this->getJson('/api/dashboard')->assertUnauthorized();
});
