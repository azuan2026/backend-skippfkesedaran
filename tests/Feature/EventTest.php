<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\Event;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Siti']);
    $this->lain = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Lain']);

    $this->jenis = DB::table('jenis_event')->where('nama', 'Pameran')->value('id');
    $this->kuantan = DB::table('daerah')->where('nama', 'Kuantan')->value('id');

    $this->payload = fn (array $over = []) => array_merge([
        'nama' => 'Pameran Kenali Ubat Anda',
        'jenisEventId' => $this->jenis,
        'mula' => '2027-01-15T09:00:00+08:00',
        'tamat' => '2027-01-15T13:00:00+08:00',
        'daerahId' => $this->kuantan,
        'tempat' => 'East Coast Mall',
        'penganjur' => 'CPF Pahang',
        'sasaranPeserta' => 200,
        'picId' => $this->ali->id,
        'pegawaiIds' => [$this->siti->id],
    ], $over);

    $this->cadang = function (User $as, array $over = []) {
        return $this->actingAs($as)->postJson('/api/events', ($this->payload)($over))->assertCreated()->json('data.id');
    };
});

it('pegawai mencadang event; masa disimpan tepat (zon waktu)', function () {
    $res = $this->actingAs($this->ali)->postJson('/api/events', ($this->payload)())->assertCreated();

    $res->assertJsonPath('data.status', 'cadangan')
        ->assertJsonPath('data.pic.id', $this->ali->id)
        ->assertJsonPath('data.jenisEvent.nama', 'Pameran')
        ->assertJsonPath('data.daerah.nama', 'Kuantan')
        ->assertJsonPath('data.kebenaran.edit', true)
        ->assertJsonPath('data.kebenaran.semak', false)
        ->assertJsonCount(1, 'data.pegawai');

    expect($res->json('data.mula'))->toBe('2027-01-15T01:00:00+00:00');
    expect(AuditLog::where('tindakan', 'event.cipta')->count())->toBe(1);
});

it('validasi borang', function () {
    $this->actingAs($this->ali)->postJson('/api/events', ($this->payload)([
        'tamat' => '2027-01-15T08:00:00+08:00', 'tempat' => null, 'picId' => null,
    ]))->assertUnprocessable()->assertJsonValidationErrors(['tamat', 'tempat', 'picId']);

    $menunggu = User::factory()->menunggu()->create();
    $this->actingAs($this->ali)->postJson('/api/events', ($this->payload)(['picId' => $menunggu->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['picId']);
});

it('cadangan hanya dilihat pencipta, PIC, pegawai terlibat dan penyelaras', function () {
    $id = ($this->cadang)($this->ali);

    foreach ([$this->ali, $this->siti, $this->penyelaras] as $u) {
        $this->actingAs($u)->getJson("/api/events/{$id}")->assertOk();
    }
    $this->actingAs($this->lain)->getJson("/api/events/{$id}")->assertNotFound();
    $this->actingAs($this->lain)->getJson('/api/events')->assertOk()->assertJsonCount(0, 'data');

    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus")->assertOk()->assertJsonPath('data.status', 'diluluskan');
    $this->actingAs($this->lain)->getJson("/api/events/{$id}")->assertOk();
    $this->actingAs($this->lain)->getJson('/api/events')->assertJsonCount(1, 'data');
});

it('hanya penyelaras boleh lulus / tolak', function () {
    $id = ($this->cadang)($this->ali);

    $this->actingAs($this->ali)->postJson("/api/events/{$id}/lulus")->assertForbidden();
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/tolak")->assertUnprocessable();
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/tolak", ['sebab' => 'Tarikh bertembung dengan cuti'])
        ->assertOk()
        ->assertJsonPath('data.status', 'ditolak')
        ->assertJsonPath('data.sebab', 'Tarikh bertembung dengan cuti');

    // Sudah disemak → tidak boleh dilulus lagi
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus")->assertStatus(409);

    expect(AuditLog::where('tindakan', 'event.tolak')->exists())->toBeTrue();
});

it('event ditolak disunting pencipta → dihantar semula sebagai cadangan', function () {
    $id = ($this->cadang)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/tolak", ['sebab' => 'Tukar tarikh']);

    $this->actingAs($this->ali)->putJson("/api/events/{$id}", ($this->payload)(['mula' => '2027-01-16T09:00:00+08:00', 'tamat' => '2027-01-16T12:00:00+08:00']))
        ->assertOk()
        ->assertJsonPath('data.status', 'cadangan')
        ->assertJsonPath('data.sebab', null);

    // Pegawai lain tidak boleh sunting
    $this->actingAs($this->siti)->putJson("/api/events/{$id}", ($this->payload)())->assertForbidden();
});

it('selepas diluluskan, hanya penyelaras boleh sunting', function () {
    $id = ($this->cadang)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus");

    $this->actingAs($this->ali)->putJson("/api/events/{$id}", ($this->payload)())->assertForbidden();
    $this->actingAs($this->penyelaras)->putJson("/api/events/{$id}", ($this->payload)(['nama' => 'Nama baharu']))
        ->assertOk()
        ->assertJsonPath('data.status', 'diluluskan')
        ->assertJsonPath('data.nama', 'Nama baharu');
});

it('amaran pertindihan jadual pegawai', function () {
    $a = ($this->cadang)($this->ali);

    // Siti terlibat dalam event A; event B bertindih masa dengan Siti sebagai PIC
    $res = $this->actingAs($this->siti)->postJson('/api/events', ($this->payload)([
        'nama' => 'Ceramah', 'mula' => '2027-01-15T12:00:00+08:00', 'tamat' => '2027-01-15T15:00:00+08:00',
        'picId' => $this->siti->id, 'pegawaiIds' => [],
    ]))->assertCreated();

    expect($res->json('pertindihan'))->toHaveCount(1)
        ->and($res->json('pertindihan.0.event.id'))->toBe($a)
        ->and($res->json('pertindihan.0.pegawai.id'))->toBe($this->siti->id);

    // Endpoint semakan: masa tidak bertindih → tiada amaran
    $this->actingAs($this->ali)->postJson('/api/events/semak-pertindihan', [
        'mula' => '2027-01-15T13:00:00+08:00', 'tamat' => '2027-01-15T14:00:00+08:00',
        'picId' => $this->ali->id, 'pegawaiIds' => [],
    ])->assertOk()->assertJsonCount(0, 'data');

    // Event dibatalkan tidak dikira
    $this->actingAs($this->ali)->postJson("/api/events/{$a}/batal", ['sebab' => 'Penganjur tarik diri'])->assertOk();
    $this->actingAs($this->ali)->postJson('/api/events/semak-pertindihan', [
        'mula' => '2027-01-15T10:00:00+08:00', 'tamat' => '2027-01-15T11:00:00+08:00', 'picId' => $this->ali->id,
    ])->assertJsonCount(0, 'data');
});

it('laporan selepas event → selesai', function () {
    $id = ($this->cadang)($this->ali, [
        'mula' => now()->subDays(2)->toIso8601String(), 'tamat' => now()->subDay()->toIso8601String(),
    ]);
    $report = ['pesertaSebenar' => 180, 'ringkasan' => 'Sambutan baik.', 'isu' => null];

    // Belum diluluskan
    $this->actingAs($this->ali)->postJson("/api/events/{$id}/laporan", $report)->assertForbidden();
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus")->assertOk()->assertJsonPath('data.kebenaran.laporan', true);

    // Bukan PIC
    $this->actingAs($this->siti)->postJson("/api/events/{$id}/laporan", $report)->assertForbidden();
    $this->actingAs($this->ali)->postJson("/api/events/{$id}/laporan", ['ringkasan' => ''])->assertUnprocessable();

    $this->actingAs($this->ali)->postJson("/api/events/{$id}/laporan", $report)
        ->assertOk()
        ->assertJsonPath('data.status', 'selesai')
        ->assertJsonPath('data.laporan.pesertaSebenar', 180)
        ->assertJsonPath('data.laporan.dihantarOleh.id', $this->ali->id);

    // Tidak boleh hantar dua kali
    $this->actingAs($this->ali)->postJson("/api/events/{$id}/laporan", $report)->assertForbidden();
});

it('laporan ditolak sebelum event tamat', function () {
    $id = ($this->cadang)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus");

    $this->actingAs($this->ali)->postJson("/api/events/{$id}/laporan", ['pesertaSebenar' => 1, 'ringkasan' => 'x'])
        ->assertForbidden()
        ->assertJsonPath('message', 'Laporan hanya boleh dihantar selepas event tamat.');
});

it('pembatalan: pencipta untuk cadangan, penyelaras untuk diluluskan', function () {
    $id = ($this->cadang)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/lulus");

    $this->actingAs($this->ali)->postJson("/api/events/{$id}/batal", ['sebab' => 'x'])->assertForbidden();
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/batal")->assertUnprocessable();
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$id}/batal", ['sebab' => 'Hujan lebat'])
        ->assertOk()->assertJsonPath('data.status', 'dibatalkan');
});

it('tapis julat tarikh dan event saya', function () {
    ($this->cadang)($this->ali);
    ($this->cadang)($this->lain, [
        'nama' => 'Februari', 'mula' => '2027-02-10T09:00:00+08:00', 'tamat' => '2027-02-10T12:00:00+08:00',
        'picId' => $this->lain->id, 'pegawaiIds' => [],
    ]);

    $names = fn ($res) => collect($res->json('data'))->pluck('nama')->all();

    expect($names($this->actingAs($this->penyelaras)->getJson('/api/events?dari=2027-02-01T00:00:00%2B08:00&hingga=2027-03-01T00:00:00%2B08:00')))
        ->toBe(['Februari']);
    expect($names($this->actingAs($this->siti)->getJson('/api/events?saya=1')))->toBe(['Pameran Kenali Ubat Anda']);
    expect($names($this->actingAs($this->penyelaras)->getJson('/api/events?status=cadangan')))->toHaveCount(2);
});

it('direktori pegawai hanya pengguna aktif', function () {
    User::factory()->menunggu()->create(['name' => 'Baharu']);
    $names = collect($this->actingAs($this->ali)->getJson('/api/pegawai')->assertOk()->json('data'))->pluck('name');

    expect($names)->toContain('Ali', 'Siti')->not->toContain('Baharu');
});

it('tanpa sesi → 401', function () {
    $this->getJson('/api/events')->assertUnauthorized();
    expect(Event::count())->toBe(0);
});
