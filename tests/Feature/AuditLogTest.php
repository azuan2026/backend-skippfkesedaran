<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use Database\Seeders\ReferenceSeeder;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->super = User::factory()->withRoles(Role::Superadmin)->create(['name' => 'Super']);
});

it('superadmin boleh lihat, tapis & muka surat', function () {
    AuditLog::record($this->super->id, 'rujukan.cipta', 'daerah', 1, ['nama' => 'A']);
    AuditLog::record($this->super->id, 'rujukan.kemaskini', 'daerah', 1);
    AuditLog::record($this->super->id, 'auth.login', 'session');

    $this->actingAs($this->super)->getJson('/api/admin/audit-logs?tindakan=rujukan')
        ->assertOk()
        ->assertJsonPath('total', 2)
        ->assertJsonPath('data.0.pengguna.name', 'Super')
        ->assertJsonPath('data.0.tindakan', 'rujukan.kemaskini');

    $this->actingAs($this->super)->getJson('/api/admin/audit-logs?pageSize=1&page=2')
        ->assertJsonPath('total', 3)
        ->assertJsonPath('page', 2)
        ->assertJsonCount(1, 'data');
});

it('audit log tidak boleh diubah atau dipadam', function () {
    $log = AuditLog::record(null, 'x', 'y');
    expect(fn () => $log->update(['tindakan' => 'z']))->toThrow(LogicException::class);
    expect(fn () => $log->delete())->toThrow(LogicException::class);
});

it('wildcard dalam carian tindakan tidak disalah guna', function () {
    AuditLog::record(null, 'auth.login', 'session');
    $this->actingAs($this->super)->getJson('/api/admin/audit-logs?tindakan=%25')->assertJsonPath('total', 0);
});
