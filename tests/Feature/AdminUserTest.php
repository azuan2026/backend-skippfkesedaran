<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->super = User::factory()->withRoles(Role::Superadmin, Role::Pegawai)->create();
    $this->pending = User::factory()->menunggu()->create(['email' => 'baru@moh.gov.my', 'name' => 'Pegawai Baru']);
});

it('pengguna belum aktif ditolak dari semua API kecuali /me', function (string $path) {
    $this->actingAs($this->pending)->getJson($path)->assertForbidden()->assertJson(['error' => 'inactive']);
})->with(['/api/ref/daerah', '/api/admin/users', '/api/admin/audit-logs']);

it('/me tanpa sesi → 401', function () {
    $this->getJson('/api/me')->assertUnauthorized();
});

it('selain superadmin ditolak dari panel admin', function (Role $role) {
    $u = User::factory()->withRoles($role)->create();
    $this->actingAs($u)->getJson('/api/admin/users')->assertForbidden()->assertJson(['error' => 'forbidden']);
    $this->actingAs($u)->getJson('/api/admin/audit-logs')->assertForbidden();
    $this->actingAs($u)->patchJson("/api/admin/users/{$this->pending->id}", ['status' => 'aktif'])->assertForbidden();
})->with([Role::Penyelaras, Role::PengurusStor, Role::Pegawai]);

it('superadmin senarai & tapis pengguna', function () {
    $this->actingAs($this->super)->getJson('/api/admin/users?status=menunggu')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.email', 'baru@moh.gov.my')
        ->assertJsonStructure(['data' => [['id', 'name', 'email', 'image', 'status', 'jawatan', 'gred', 'createdAt', 'roles']]]);

    $this->actingAs($this->super)->getJson('/api/admin/users?q=BARU')->assertJsonCount(1, 'data');
});

it('aktifkan → status aktif + peranan pegawai + audit', function () {
    $this->actingAs($this->super)
        ->patchJson("/api/admin/users/{$this->pending->id}", ['status' => 'aktif'])
        ->assertOk();

    $u = $this->pending->fresh();
    expect($u->isActive())->toBeTrue()->and($u->roles())->toBe(['pegawai']);
    expect(AuditLog::where('tindakan', 'pengguna.status.aktif')->where('entiti_id', $u->id)->exists())->toBeTrue();

    $this->actingAs($u)->getJson('/api/ref/daerah')->assertOk();
});

it('tukar peranan direkod dengan nilai lama & baharu', function () {
    $this->pending->syncRoles([Role::Pegawai]);
    $this->actingAs($this->super)
        ->patchJson("/api/admin/users/{$this->pending->id}", ['roles' => ['pegawai', 'pengurus_stor']])
        ->assertOk();

    expect($this->pending->fresh()->roles())->toEqualCanonicalizing(['pegawai', 'pengurus_stor']);
    expect(AuditLog::firstWhere('tindakan', 'pengguna.peranan.tukar')->data)
        ->toMatchArray(['dari' => ['pegawai'], 'ke' => ['pegawai', 'pengurus_stor']]);
});

it('peranan tidak sah atau kosong ditolak', function (array $body) {
    $this->actingAs($this->super)->patchJson("/api/admin/users/{$this->pending->id}", $body)->assertUnprocessable();
})->with([
    'tidak wujud' => [['roles' => ['raja']]],
    'kosong' => [['roles' => []]],
    'status salah' => [['status' => 'entah']],
    'tiada perubahan' => [[]],
]);

it('nyahaktif → semua sesi dipadam & akses ditolak', function () {
    $this->pending->update(['status' => 'aktif']);
    DB::table('sessions')->insert([
        'id' => 's1', 'user_id' => $this->pending->id, 'payload' => '', 'last_activity' => time(),
    ]);

    $this->actingAs($this->super)
        ->patchJson("/api/admin/users/{$this->pending->id}", ['status' => 'nyahaktif'])
        ->assertOk();

    expect(DB::table('sessions')->where('user_id', $this->pending->id)->count())->toBe(0);
    $this->actingAs($this->pending->fresh())->getJson('/api/ref/daerah')->assertForbidden();
});

it('superadmin tidak boleh kunci diri sendiri', function (array $body) {
    $this->actingAs($this->super)
        ->patchJson("/api/admin/users/{$this->super->id}", $body)
        ->assertStatus(400)
        ->assertJson(['error' => 'self_lockout']);
})->with([
    [['status' => 'nyahaktif']],
    [['roles' => ['pegawai']]],
]);

it('kemas kini jawatan & gred', function () {
    $this->actingAs($this->super)
        ->patchJson("/api/admin/users/{$this->pending->id}", ['jawatan' => 'Pegawai Farmasi', 'gred' => 'UF48'])
        ->assertOk();
    expect($this->pending->fresh())->jawatan->toBe('Pegawai Farmasi')->gred->toBe('UF48');
    expect(AuditLog::where('tindakan', 'pengguna.kemaskini')->exists())->toBeTrue();
});

it('pengguna tidak wujud → 404', function () {
    $this->actingAs($this->super)->patchJson('/api/admin/users/tiada', ['status' => 'aktif'])->assertNotFound();
});
