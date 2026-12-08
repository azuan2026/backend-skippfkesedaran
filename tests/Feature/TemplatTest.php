<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\BahanStorage;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Http\UploadedFile;
use Tests\Fakes\FakeBahanStorage;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->storage = new FakeBahanStorage;
    $this->app->instance(BahanStorage::class, $this->storage);
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create();
    $this->pegawai = User::factory()->withRoles(Role::Pegawai)->create();
    $this->stor = User::factory()->withRoles(Role::PengurusStor, Role::Pegawai)->create();

    $this->docx = function (string $name = 'Kertas Kerja.docx', string $text = 'v1') {
        $path = tempnam(sys_get_temp_dir(), 'tpl');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->addFromString('word/document.xml', "<w:document>{$text}</w:document>");
        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    };
});

it('penyelaras muat naik templat, versi baharu, pegawai muat turun ikut versi', function () {
    $t = $this->actingAs($this->penyelaras)->post('/api/templat', [
        'tajuk' => 'Kertas Kerja Pameran', 'kategori' => 'kertas_kerja', 'keterangan' => 'Format standard CPF',
        'fail' => ($this->docx)(), 'catatan' => 'Versi asal',
    ], ['accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.versi', 1)->assertJsonPath('data.fail.format', 'docx')
        ->assertJsonPath('data.kebenaran.urus', true)->json('data');
    expect($this->storage->objects)->toHaveCount(1);

    $this->actingAs($this->penyelaras)->post("/api/templat/{$t['id']}/versi", [
        'fail' => ($this->docx)('Kertas Kerja (2).docx', 'v2'), 'catatan' => 'Tambah logo baharu',
    ], ['accept' => 'application/json'])->assertOk()
        ->assertJsonPath('data.versi', 2)->assertJsonCount(2, 'data.sejarahVersi')
        ->assertJsonPath('data.sejarahVersi.0.catatan', 'Tambah logo baharu');

    // Pegawai: senarai, butiran (tiada kebenaran urus), muat turun
    $this->actingAs($this->pegawai)->getJson('/api/templat?kategori=kertas_kerja')
        ->assertJsonCount(1, 'data')->assertJsonPath('kebenaran.urus', false);
    $this->actingAs($this->pegawai)->getJson('/api/templat?kategori=surat')->assertJsonCount(0, 'data');
    $this->actingAs($this->pegawai)->getJson('/api/templat?q=pameran')->assertJsonCount(1, 'data');
    $this->actingAs($this->pegawai)->getJson("/api/templat/{$t['id']}")->assertJsonPath('data.kebenaran.urus', false);
    $url = $this->actingAs($this->pegawai)->getJson("/api/templat/{$t['id']}/muat-turun")->assertOk()->json('data');
    expect($url['namaFail'])->toBe('Kertas Kerja Pameran v2.docx');
    expect($url['url'])->toContain('/v2-');
    $old = $this->actingAs($this->pegawai)->getJson("/api/templat/{$t['id']}/muat-turun?versi=1")->assertOk()->json('data');
    expect($old['namaFail'])->toBe('Kertas Kerja Pameran.docx');
    expect($old['url'])->toContain('/v1-');
    $this->actingAs($this->pegawai)->getJson("/api/templat/{$t['id']}/muat-turun?versi=9")->assertNotFound();
    $this->actingAs($this->pegawai)->getJson("/api/templat/{$t['id']}")->assertJsonPath('data.muatTurun', 2);

    expect(AuditLog::where('entiti', 'templat')->pluck('tindakan')->all())->toBe(['templat.cipta', 'templat.versi']);
});

it('hanya penyelaras/superadmin boleh urus; fail berbahaya ditolak', function () {
    $this->actingAs($this->pegawai)->post('/api/templat', [
        'tajuk' => 'X', 'kategori' => 'surat', 'fail' => ($this->docx)(),
    ], ['accept' => 'application/json'])->assertForbidden();
    $this->actingAs($this->stor)->post('/api/templat', [
        'tajuk' => 'X', 'kategori' => 'surat', 'fail' => ($this->docx)(),
    ], ['accept' => 'application/json'])->assertForbidden();

    // .exe dinamakan semula .docx
    $exe = tempnam(sys_get_temp_dir(), 'exe');
    file_put_contents($exe, "MZ\x90\x00".str_repeat("\x00", 200).'This program cannot be run in DOS mode');
    $this->actingAs($this->penyelaras)->post('/api/templat', [
        'tajuk' => 'Surat', 'kategori' => 'surat', 'fail' => new UploadedFile($exe, 'surat.docx', null, null, true),
    ], ['accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('fail');
    // sambungan tidak dibenarkan
    $this->actingAs($this->penyelaras)->post('/api/templat', [
        'tajuk' => 'Skrip', 'kategori' => 'lain', 'fail' => UploadedFile::fake()->createWithContent('a.sh', "#!/bin/sh\necho hi"),
    ], ['accept' => 'application/json'])->assertUnprocessable();
    // tiada fail / kategori tak sah
    $this->actingAs($this->penyelaras)->post('/api/templat', ['tajuk' => 'X', 'kategori' => 'resepi'], ['accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonValidationErrors(['kategori', 'fail']);

    $t = $this->actingAs($this->penyelaras)->post('/api/templat', [
        'tajuk' => 'Surat Jemputan', 'kategori' => 'surat', 'fail' => ($this->docx)('jemputan.docx'),
    ], ['accept' => 'application/json'])->assertCreated()->json('data');
    $this->actingAs($this->penyelaras)->putJson("/api/templat/{$t['id']}", ['tajuk' => 'Surat Jemputan Rasmi', 'kategori' => 'surat'])
        ->assertOk()->assertJsonPath('data.tajuk', 'Surat Jemputan Rasmi');
    $this->actingAs($this->pegawai)->deleteJson("/api/templat/{$t['id']}")->assertForbidden();
    $this->actingAs($this->penyelaras)->deleteJson("/api/templat/{$t['id']}")->assertOk();
    $this->actingAs($this->pegawai)->getJson('/api/templat')->assertJsonCount(0, 'data');
    expect($this->storage->objects)->toHaveCount(1); // soft delete: fail kekal
});
