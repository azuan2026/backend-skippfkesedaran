<?php

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\InventoriItem;
use App\Models\InventoriUnit;
use App\Models\User;
use App\Services\BahanStorage;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Fakes\FakeBahanStorage;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->storage = new FakeBahanStorage;
    $this->app->instance(BahanStorage::class, $this->storage);
    $this->stor = User::factory()->withRoles(Role::PengurusStor, Role::Pegawai)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create();
    $this->kat = (int) DB::table('kategori_inventori')->where('nama', 'Khemah')->value('id');

    $this->cipta = fn (array $over = []) => $this->actingAs($this->stor)->postJson('/api/inventori', array_merge([
        'nama' => 'Khemah 10x10', 'kategoriId' => $this->kat, 'jenis' => 'berunit', 'kuantiti' => 3,
        'lokasiSimpanan' => 'Stor A, rak 2',
    ], $over));
});

it('pengurus stor daftar item berunit: kod auto, unit dengan kod sendiri, sejarah & audit', function () {
    $res = ($this->cipta)()->assertCreated()
        ->assertJsonPath('data.kod', 'INV-0001')
        ->assertJsonPath('data.ringkasan.jumlah', 3)
        ->assertJsonPath('data.ringkasan.tersedia', 3)
        ->assertJsonPath('data.kebenaran.urus', true);
    expect(collect($res->json('data.units'))->pluck('kod')->all())->toBe(['INV-0001-01', 'INV-0001-02', 'INV-0001-03']);

    ($this->cipta)(['nama' => 'Risalah ubat', 'jenis' => 'pukal', 'kuantiti' => 500])->assertCreated()
        ->assertJsonPath('data.kod', 'INV-0002')
        ->assertJsonPath('data.units', [])
        ->assertJsonPath('data.ringkasan.tersedia', 500);

    $id = $res->json('data.id');
    $this->actingAs($this->stor)->postJson("/api/inventori/{$id}/unit", ['bilangan' => 2])->assertOk()
        ->assertJsonPath('data.units.4.kod', 'INV-0001-05');
    $this->actingAs($this->ali)->getJson("/api/inventori/{$id}/sejarah")->assertOk()
        ->assertJsonPath('data.0.jenis', 'unit_tambah')->assertJsonPath('data.1.jenis', 'daftar');
    expect(AuditLog::where('tindakan', 'inventori.cipta')->count())->toBe(2);
});

it('pegawai biasa boleh lihat tetapi tidak boleh urus', function () {
    $id = ($this->cipta)()->json('data.id');
    $this->actingAs($this->ali)->getJson('/api/inventori')->assertOk()->assertJsonPath('total', 1);
    $this->actingAs($this->ali)->getJson("/api/inventori/{$id}")->assertOk()->assertJsonPath('data.kebenaran.urus', false);
    $this->actingAs($this->ali)->postJson('/api/inventori', [])->assertForbidden();
    $this->actingAs($this->ali)->putJson("/api/inventori/{$id}", ['nama' => 'X'])->assertForbidden();
    $this->actingAs($this->ali)->postJson("/api/inventori/{$id}/unit", ['bilangan' => 1])->assertForbidden();
});

it('status unit: penyelenggaraan/hilang direkod; dipinjam tidak boleh ditetapkan manual', function () {
    $item = ($this->cipta)()->json('data');
    $unit = $item['units'][0]['id'];
    $this->actingAs($this->stor)->patchJson("/api/inventori/unit/{$unit}", ['status' => 'penyelenggaraan', 'catatan' => 'Tiang patah'])
        ->assertOk()->assertJsonPath('data.status', 'penyelenggaraan');
    $this->actingAs($this->stor)->patchJson("/api/inventori/unit/{$unit}", ['status' => 'dipinjam'])->assertUnprocessable();

    $this->actingAs($this->stor)->getJson("/api/inventori/{$item['id']}")
        ->assertJsonPath('data.ringkasan.tersedia', 2)->assertJsonPath('data.ringkasan.penyelenggaraan', 1);
    $this->actingAs($this->stor)->getJson("/api/inventori/{$item['id']}/sejarah")
        ->assertJsonPath('data.0.jenis', 'status')->assertJsonPath('data.0.ke', 'penyelenggaraan')
        ->assertJsonPath('data.0.catatan', 'Tiang patah');

    // Unit yang sedang dipinjam tak boleh diubah manual
    InventoriUnit::whereKey($item['units'][1]['id'])->update(['status' => 'dipinjam']);
    $this->actingAs($this->stor)->patchJson("/api/inventori/unit/{$item['units'][1]['id']}", ['status' => 'hilang'])->assertConflict();
    $this->actingAs($this->stor)->deleteJson("/api/inventori/{$item['id']}")->assertConflict();
});

it('pelarasan stok pukal: tak boleh jadi negatif, sebab wajib', function () {
    $id = ($this->cipta)(['jenis' => 'pukal', 'kuantiti' => 100])->json('data.id');
    $this->actingAs($this->stor)->postJson("/api/inventori/{$id}/stok", ['perubahan' => -30])->assertUnprocessable()
        ->assertJsonValidationErrors('catatan');
    $this->actingAs($this->stor)->postJson("/api/inventori/{$id}/stok", ['perubahan' => -30, 'catatan' => 'Diedar di sekolah'])
        ->assertOk()->assertJsonPath('data.kuantiti', 70);
    $this->actingAs($this->stor)->postJson("/api/inventori/{$id}/stok", ['perubahan' => -71, 'catatan' => 'x'])
        ->assertUnprocessable()->assertJsonPath('message', 'Stok tidak mencukupi (ada 70).');
});

it('carian & penapis, termasuk kod unit', function () {
    ($this->cipta)();
    ($this->cipta)(['nama' => 'TV 55 inci', 'jenis' => 'berunit', 'kuantiti' => 1,
        'kategoriId' => DB::table('kategori_inventori')->where('nama', 'Elektronik (TV/Skrin)')->value('id')]);
    ($this->cipta)(['nama' => 'Risalah', 'jenis' => 'pukal', 'kuantiti' => 0,
        'kategoriId' => DB::table('kategori_inventori')->where('nama', 'Risalah & Cetakan')->value('id')]);

    $get = fn (string $q) => collect($this->actingAs($this->ali)->getJson("/api/inventori?{$q}")->json('data'))->pluck('nama')->all();
    expect($get('q=tv'))->toBe(['TV 55 inci']);
    expect($get('q=INV-0001-02'))->toBe(['Khemah 10x10']);
    expect($get('jenis=pukal'))->toBe(['Risalah']);
    expect($get('status=tersedia'))->toBe(['Khemah 10x10', 'TV 55 inci']);
    expect($get("kategoriId={$this->kat}"))->toBe(['Khemah 10x10']);
});

it('imbas kod: unit atau item', function () {
    $item = ($this->cipta)()->json('data');
    $this->actingAs($this->ali)->getJson('/api/inventori/kod/inv-0001-02')->assertOk()
        ->assertJsonPath('data.itemId', $item['id'])->assertJsonPath('data.unitId', $item['units'][1]['id']);
    $this->actingAs($this->ali)->getJson('/api/inventori/kod/INV-0001')->assertOk()->assertJsonPath('data.unitId', null);
    $this->actingAs($this->ali)->getJson('/api/inventori/kod/INV-9999')->assertNotFound();
});

it('gambar item: dikecilkan + thumbnail; fail bukan gambar ditolak', function () {
    $id = ($this->cipta)()->json('data.id');
    $res = $this->actingAs($this->stor)->post("/api/inventori/{$id}/gambar", [
        'gambar' => UploadedFile::fake()->image('khemah.png', 3000, 2000),
    ], ['accept' => 'application/json'])->assertOk();
    expect($res->json('data.gambarUrl'))->not->toBeNull();
    $item = InventoriItem::find($id);
    [$w, $h] = getimagesizefromstring($this->storage->objects[$item->gambar_key]);
    expect([$w, $h])->toBe([1600, 1067]);
    [$tw] = getimagesizefromstring($this->storage->objects[$item->thumbnail_key]);
    expect($tw)->toBe(480);

    $this->actingAs($this->stor)->post("/api/inventori/{$id}/gambar", [
        'gambar' => UploadedFile::fake()->createWithContent('palsu.jpg', '<html>bukan gambar</html>'),
    ], ['accept' => 'application/json'])->assertUnprocessable();

    $old = $item->gambar_key;
    $this->actingAs($this->stor)->deleteJson("/api/inventori/{$id}/gambar")->assertOk()->assertJsonPath('data.gambarUrl', null);
    expect($this->storage->objects)->not->toHaveKey($old);
});

it('import: semak dahulu, semua-atau-tiada, kategori baharu pilihan', function () {
    $baris = [
        ['nama' => 'Banner Ubat Palsu', 'kategori' => 'banner / bunting', 'jenis' => 'Berunit', 'kuantiti' => '2', 'lokasiSimpanan' => 'Stor B', 'nilai' => 'RM 1,200.50'],
        ['nama' => 'Beg kertas', 'kategori' => 'Cenderahati', 'jenis' => 'pukal', 'kuantiti' => '300'],
        ['nama' => '', 'kategori' => 'Khemah', 'jenis' => 'apa', 'kuantiti' => 'dua'],
    ];
    $res = $this->actingAs($this->stor)->postJson('/api/inventori/import', ['baris' => $baris, 'simpan' => false])->assertOk();
    expect($res->json('data.ralat'))->toHaveCount(2);
    expect($res->json('data.ralat.0'))->toMatchArray(['baris' => 3]);
    expect($res->json('data.ralat.1.mesej'))->toContain('Nama kosong')->toContain('Jenis mesti')->toContain('Kuantiti mesti');

    // Simpan dengan ralat → 422, tiada apa disimpan
    $this->actingAs($this->stor)->postJson('/api/inventori/import', ['baris' => $baris, 'simpan' => true])->assertUnprocessable();
    expect(InventoriItem::count())->toBe(0);

    // Buang baris rosak, benarkan kategori baharu
    $ok = array_slice($baris, 0, 2);
    $this->actingAs($this->stor)->postJson('/api/inventori/import', ['baris' => $ok, 'simpan' => false, 'kategoriBaharu' => true])
        ->assertOk()->assertJsonPath('data.ralat', [])->assertJsonPath('data.kategoriBaharu', ['Cenderahati'])->assertJsonPath('data.unit', 2);
    $this->actingAs($this->stor)->postJson('/api/inventori/import', ['baris' => $ok, 'simpan' => true, 'kategoriBaharu' => true])
        ->assertCreated()->assertJsonPath('data.dicipta', 2);

    $banner = InventoriItem::where('nama', 'Banner Ubat Palsu')->first();
    expect($banner->kod)->toBe('INV-0001')->and($banner->nilai)->toBe('1200.50')->and($banner->units()->count())->toBe(2);
    expect(InventoriItem::where('nama', 'Beg kertas')->value('kuantiti'))->toBe(300);
    expect(DB::table('kategori_inventori')->where('nama', 'Cenderahati')->exists())->toBeTrue();
});

it('label QR: satu setiap unit aktif, satu untuk item pukal', function () {
    $a = ($this->cipta)()->json('data');
    $b = ($this->cipta)(['nama' => 'Risalah', 'jenis' => 'pukal', 'kuantiti' => 10])->json('data');
    InventoriUnit::whereKey($a['units'][2]['id'])->update(['status' => 'dilupus']);
    $res = $this->actingAs($this->stor)->postJson('/api/inventori/label', ['ids' => [$a['id'], $b['id']]])->assertOk();
    expect(collect($res->json('data'))->pluck('kod')->all())->toBe(['INV-0001-01', 'INV-0001-02', 'INV-0002']);
});
