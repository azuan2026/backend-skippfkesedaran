<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\InventoriItem;
use App\Models\InventoriUnit;
use App\Models\Pinjaman;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 02:00:00'); // Rabu 10:00 MYT
    $this->seed(ReferenceSeeder::class);
    $this->stor = User::factory()->withRoles(Role::PengurusStor, Role::Pegawai)->create();
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create();
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create();
    $kat = DB::table('kategori_inventori')->value('id');

    $this->item = fn (string $jenis, int $qty, string $nama = 'Khemah') => $this->actingAs($this->stor)
        ->postJson('/api/inventori', ['nama' => $nama, 'kategoriId' => $kat, 'jenis' => $jenis, 'kuantiti' => $qty])
        ->assertCreated()->json('data');

    $this->mohon = fn (User $u, array $items, string $dari = '2026-12-10', string $hingga = '2026-12-12', array $over = []) => $this->actingAs($u)
        ->postJson('/api/pinjaman', array_merge([
            'tujuan' => 'Pameran di sekolah', 'tarikhAmbil' => $dari, 'tarikhPulang' => $hingga, 'item' => $items,
        ], $over));
});

it('aliran penuh: mohon → lulus → keluar (imbas unit) → bergerak → pulang (satu rosak) → selesai', function () {
    $khemah = ($this->item)('berunit', 3);
    $risalah = ($this->item)('pukal', 500, 'Risalah');

    $p = ($this->mohon)($this->ali, [['itemId' => $khemah['id'], 'kuantiti' => 2], ['itemId' => $risalah['id'], 'kuantiti' => 200]])
        ->assertCreated()->assertJsonPath('data.kod', 'PJ-2026-0001')->assertJsonPath('data.status', 'dimohon')->json('data');

    // Pegawai & stor tak boleh lulus; penyelaras boleh
    $this->actingAs($this->ali)->postJson("/api/pinjaman/{$p['id']}/lulus")->assertForbidden();
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/keluar", ['unitIds' => [], 'pukal' => []])->assertForbidden();
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/lulus")->assertOk()
        ->assertJsonPath('data.status', 'diluluskan')->assertJsonPath('data.kebenaran.semak', false);

    // Stor imbas: unit item lain ditolak
    $lain = ($this->item)('berunit', 1, 'TV');
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/keluar", [
        'unitIds' => [$lain['units'][0]['id']], 'pukal' => [],
    ])->assertUnprocessable()->assertJsonPath('message', "{$lain['units'][0]['kod']} bukan sebahagian daripada pinjaman ini.");

    $baris = collect($p['baris'])->keyBy(fn ($b) => $b['item']['jenis']);
    $u1 = $khemah['units'][0]['id'];
    $u2 = $khemah['units'][1]['id'];
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/keluar", [
        'unitIds' => [$u1, $u2], 'pukal' => [['barisId' => $baris['pukal']['id'], 'kuantiti' => 200]],
    ])->assertOk()->assertJsonPath('data.status', 'dikeluarkan')->assertJsonPath('data.kebenaran.pulang', true);

    expect(InventoriUnit::find($u1)->status->value)->toBe('dipinjam');
    expect(InventoriItem::find($risalah['id'])->kuantiti)->toBe(300);
    $this->actingAs($this->ali)->getJson("/api/inventori/{$khemah['id']}")
        ->assertJsonPath('data.units.0.pinjaman.kod', 'PJ-2026-0001')->assertJsonPath('data.units.2.pinjaman', null);
    $this->actingAs($this->stor)->getJson("/api/pinjaman/unit/{$u1}")->assertOk()->assertJsonPath('data.id', $p['id']);

    $board = $this->actingAs($this->siti)->getJson('/api/pinjaman/bergerak')->assertOk();
    expect($board->json('data'))->toHaveCount(1);
    expect($board->json('data.0.baris'))->toHaveCount(2);

    // Pulang berperingkat: u1 baik dahulu
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/pulang", [
        'unit' => [['unitId' => $u1, 'keadaan' => 'baik']], 'pukal' => [],
    ])->assertOk()->assertJsonPath('data.status', 'dikeluarkan');

    // Unit yang sudah dipulangkan tak boleh dipulangkan lagi
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/pulang", [
        'unit' => [['unitId' => $u1, 'keadaan' => 'baik']], 'pukal' => [],
    ])->assertUnprocessable();

    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/pulang", [
        'unit' => [['unitId' => $u2, 'keadaan' => 'rosak', 'catatan' => 'Kanvas koyak']],
        'pukal' => [['barisId' => $baris['pukal']['id'], 'kuantiti' => 150]],
    ])->assertOk()->assertJsonPath('data.status', 'dipulangkan');

    expect(InventoriUnit::find($u1)->status->value)->toBe('dalam_stor');
    expect(InventoriUnit::find($u2)->status->value)->toBe('penyelenggaraan');
    expect(InventoriItem::find($risalah['id'])->kuantiti)->toBe(450); // 50 terpakai
    $this->actingAs($this->stor)->getJson("/api/inventori/{$khemah['id']}/sejarah")
        ->assertJsonPath('data.0.jenis', 'pulang')->assertJsonPath('data.0.ke', 'penyelenggaraan');
    $this->actingAs($this->stor)->getJson('/api/pinjaman/bergerak')->assertJsonCount(0, 'data');
    expect(AuditLog::where('entiti', 'pinjaman')->pluck('tindakan')->all())
        ->toBe(['pinjaman.mohon', 'pinjaman.lulus', 'pinjaman.keluar', 'pinjaman.pulang', 'pinjaman.pulang']);
});

it('item yang sama tidak boleh ditempah bertindih pada tarikh sama', function () {
    $khemah = ($this->item)('berunit', 2);
    $a = ($this->mohon)($this->ali, [['itemId' => $khemah['id'], 'kuantiti' => 2]], '2026-12-10', '2026-12-12')->json('data');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$a['id']}/lulus")->assertOk();

    // Bertindih 11 Dis → ditolak semasa mohon
    ($this->mohon)($this->siti, [['itemId' => $khemah['id'], 'kuantiti' => 1]], '2026-12-11', '2026-12-11')
        ->assertUnprocessable()->assertJsonPath('error', 'tidak_tersedia')
        ->assertJsonPath('kekurangan.0.tersedia', 0);
    // Hari pulang sama (12 Dis) juga bertindih
    ($this->mohon)($this->siti, [['itemId' => $khemah['id'], 'kuantiti' => 1]], '2026-12-12', '2026-12-14')->assertUnprocessable();
    // Selepas pulang → boleh
    ($this->mohon)($this->siti, [['itemId' => $khemah['id'], 'kuantiti' => 2]], '2026-12-13', '2026-12-14')->assertCreated();

    // Ketersediaan ikut tarikh
    $get = fn ($d, $h) => collect($this->actingAs($this->siti)->getJson("/api/pinjaman/ketersediaan?dari={$d}&hingga={$h}")->json('data'))
        ->firstWhere('id', $khemah['id'])['tersedia'];
    expect($get('2026-12-11', '2026-12-11'))->toBe(0);
    expect($get('2026-12-20', '2026-12-21'))->toBe(2);

    // Unit penyelenggaraan mengurangkan kapasiti
    InventoriUnit::whereKey($khemah['units'][0]['id'])->update(['status' => 'penyelenggaraan']);
    expect($get('2026-12-20', '2026-12-21'))->toBe(1);
});

it('dua permohonan menunggu untuk unit terakhir: hanya kelulusan pertama berjaya', function () {
    $tv = ($this->item)('berunit', 1, 'TV');
    $a = ($this->mohon)($this->ali, [['itemId' => $tv['id'], 'kuantiti' => 1]])->assertCreated()->json('data');
    $b = ($this->mohon)($this->siti, [['itemId' => $tv['id'], 'kuantiti' => 1]])->assertCreated()->json('data');

    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$a['id']}/lulus")->assertOk();
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$b['id']}/lulus")->assertConflict()
        ->assertJsonPath('error', 'tidak_tersedia');
    expect(Pinjaman::find($b['id'])->status->value)->toBe('dimohon');

    // A dibatalkan → B boleh diluluskan
    $this->actingAs($this->ali)->postJson("/api/pinjaman/{$a['id']}/batal")->assertOk()->assertJsonPath('data.status', 'dibatalkan');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$b['id']}/lulus")->assertOk();
});

it('pukal: kuantiti bertindih dikira, stok kembali selepas dipulangkan', function () {
    $beg = ($this->item)('pukal', 100, 'Beg kertas');
    $a = ($this->mohon)($this->ali, [['itemId' => $beg['id'], 'kuantiti' => 60]])->json('data');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$a['id']}/lulus")->assertOk();
    ($this->mohon)($this->siti, [['itemId' => $beg['id'], 'kuantiti' => 50]], '2026-12-11', '2026-12-11')->assertUnprocessable();
    ($this->mohon)($this->siti, [['itemId' => $beg['id'], 'kuantiti' => 40]], '2026-12-11', '2026-12-11')->assertCreated();

    // Keluar melebihi stok / diminta ditolak
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$a['id']}/keluar", [
        'unitIds' => [], 'pukal' => [['barisId' => $a['baris'][0]['id'], 'kuantiti' => 61]],
    ])->assertUnprocessable();
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$a['id']}/keluar", [
        'unitIds' => [], 'pukal' => [['barisId' => $a['baris'][0]['id'], 'kuantiti' => 60]],
    ])->assertOk();
    // Selepas dikeluarkan, minggu depan masih tersedia 100 - (keluar 60 belum pulang, bukan bertindih) = 100
    $t = collect($this->actingAs($this->siti)->getJson('/api/pinjaman/ketersediaan?dari=2026-12-20&hingga=2026-12-20')->json('data'))
        ->firstWhere('id', $beg['id']);
    expect($t['tersedia'])->toBe(100);
});

it('lewat automatik: status Lewat, menempah sehingga dipulangkan', function () {
    $tv = ($this->item)('berunit', 1, 'TV');
    $p = ($this->mohon)($this->ali, [['itemId' => $tv['id'], 'kuantiti' => 1]], '2026-12-10', '2026-12-11')->json('data');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/lulus");
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/keluar", ['unitIds' => [$tv['units'][0]['id']], 'pukal' => []])->assertOk();

    Carbon::setTestNow('2026-12-11 15:00:00'); // 11 Dis 23:00 MYT: belum lewat
    Artisan::call('pinjaman:semak-lewat');
    expect(Pinjaman::find($p['id'])->status->value)->toBe('dikeluarkan');

    Carbon::setTestNow('2026-12-11 16:30:00'); // 12 Dis 00:30 MYT
    Artisan::call('pinjaman:semak-lewat');
    expect(Pinjaman::find($p['id'])->status->value)->toBe('lewat');
    expect(AuditLog::where('tindakan', 'pinjaman.lewat')->count())->toBe(1);

    // Masih di luar → tarikh akan datang tidak tersedia
    ($this->mohon)($this->siti, [['itemId' => $tv['id'], 'kuantiti' => 1]], '2026-12-20', '2026-12-20')->assertUnprocessable();

    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/pulang", [
        'unit' => [['unitId' => $tv['units'][0]['id'], 'keadaan' => 'baik']], 'pukal' => [],
    ])->assertOk()->assertJsonPath('data.status', 'dipulangkan');
    ($this->mohon)($this->siti, [['itemId' => $tv['id'], 'kuantiti' => 1]], '2026-12-20', '2026-12-20')->assertCreated();
});

it('akses & pengesahan: pegawai lain tak nampak; tujuan/event wajib; tarikh lepas ditolak; tolak → sunting → hantar semula', function () {
    $tv = ($this->item)('berunit', 1, 'TV');
    ($this->mohon)($this->ali, [['itemId' => $tv['id'], 'kuantiti' => 1]], over: ['tujuan' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('tujuan');
    ($this->mohon)($this->ali, [['itemId' => $tv['id'], 'kuantiti' => 1]], '2026-12-08', '2026-12-10')
        ->assertUnprocessable()->assertJsonValidationErrors('tarikhAmbil');

    $p = ($this->mohon)($this->ali, [['itemId' => $tv['id'], 'kuantiti' => 1]])->json('data');
    $this->actingAs($this->siti)->getJson("/api/pinjaman/{$p['id']}")->assertNotFound();
    $this->actingAs($this->siti)->getJson('/api/pinjaman?paparan=semua')->assertJsonPath('total', 0);
    $this->actingAs($this->stor)->getJson('/api/pinjaman?paparan=semua')->assertJsonPath('total', 1);
    $this->actingAs($this->penyelaras)->getJson('/api/pinjaman?paparan=semakan')->assertJsonPath('total', 1);

    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/tolak", [])->assertUnprocessable();
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/tolak", ['sebab' => 'Tukar tarikh'])
        ->assertOk()->assertJsonPath('data.status', 'ditolak')->assertJsonPath('data.kebenaran.edit', false);
    $this->actingAs($this->ali)->getJson("/api/pinjaman/{$p['id']}")->assertJsonPath('data.kebenaran.edit', true);
    $this->actingAs($this->ali)->putJson("/api/pinjaman/{$p['id']}", [
        'tujuan' => 'Pameran di sekolah', 'tarikhAmbil' => '2026-12-15', 'tarikhPulang' => '2026-12-16',
        'item' => [['itemId' => $tv['id'], 'kuantiti' => 1]],
    ])->assertOk()->assertJsonPath('data.status', 'dimohon')->assertJsonPath('data.sebab', null);
});
