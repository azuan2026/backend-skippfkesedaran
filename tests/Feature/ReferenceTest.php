<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->super = User::factory()->withRoles(Role::Superadmin)->create();
    $this->pegawai = User::factory()->withRoles(Role::Pegawai)->create();
});

it('seed ada 11 daerah Pahang', function () {
    $this->actingAs($this->pegawai)->getJson('/api/ref/daerah')
        ->assertOk()
        ->assertJsonCount(11, 'data')
        ->assertJsonFragment(['nama' => 'Kuantan']);
});

it('jenis tidak sah → 404', function () {
    $this->actingAs($this->pegawai)->getJson('/api/ref/entah')->assertNotFound();
});

it('pegawai boleh baca tetapi tidak boleh cipta/ubah', function () {
    $this->actingAs($this->pegawai)->postJson('/api/ref/jenis-event', ['nama' => 'Webinar'])->assertForbidden();
    $this->actingAs($this->pegawai)->patchJson('/api/ref/jenis-event/1', ['nama' => 'X'])->assertForbidden();
});

it('superadmin cipta; nama pendua (tak ikut huruf besar/kecil) ditolak; nyahaktif disembunyikan', function () {
    $id = $this->actingAs($this->super)->postJson('/api/ref/jenis-event', ['nama' => 'Webinar'])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($this->super)->postJson('/api/ref/jenis-event', ['nama' => 'webinar'])->assertStatus(409);

    $this->actingAs($this->super)->patchJson("/api/ref/jenis-event/{$id}", ['aktif' => false])->assertOk();

    $names = fn ($res) => collect($res->json('data'))->pluck('nama');
    expect($names($this->actingAs($this->pegawai)->getJson('/api/ref/jenis-event')))->not->toContain('Webinar');
    expect($names($this->actingAs($this->super)->getJson('/api/ref/jenis-event?semua=1')))->toContain('Webinar');
    // `semua=1` diabaikan untuk bukan superadmin
    expect($names($this->actingAs($this->pegawai)->getJson('/api/ref/jenis-event?semua=1')))->not->toContain('Webinar');

    expect(AuditLog::where('tindakan', 'like', 'rujukan.%')->count())->toBe(2);
});

it('lokasi boleh dipaut ke daerah', function () {
    $kuantan = collect($this->actingAs($this->super)->getJson('/api/ref/daerah')->json('data'))->firstWhere('nama', 'Kuantan');

    $this->actingAs($this->super)
        ->postJson('/api/ref/lokasi', ['nama' => 'Dewan Jubli Perak', 'daerahId' => $kuantan['id'], 'alamat' => 'Kuantan, Pahang'])
        ->assertCreated()
        ->assertJsonPath('data.daerahId', $kuantan['id'])
        ->assertJsonPath('data.alamat', 'Kuantan, Pahang');

    $this->actingAs($this->super)->postJson('/api/ref/lokasi', ['nama' => 'X', 'daerahId' => 9999])->assertUnprocessable();
});

it('nama kosong ditolak', function () {
    $this->actingAs($this->super)->postJson('/api/ref/daerah', ['nama' => '  '])->assertUnprocessable();
});

it('item tidak wujud → 404', function () {
    $this->actingAs($this->super)->patchJson('/api/ref/daerah/99999', ['nama' => 'X'])->assertNotFound();
});
