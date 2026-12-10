<?php

use App\Enums\EventStatus;
use App\Enums\Role;
use App\Jobs\ProsesMediaBahan;
use App\Models\AuditLog;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\User;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Fakes\FakeBahanStorage;

function jpegBytes(int $w = 40, int $h = 30): string
{
    $im = imagecreatetruecolor($w, $h);
    imagefill($im, 0, 0, imagecolorallocate($im, 15, 123, 90));
    ob_start();
    imagejpeg($im);

    return (string) ob_get_clean();
}

function mp4Bytes(int $size): string
{
    $head = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";

    return str_pad($head, $size, "\x00");
}

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->storage = new FakeBahanStorage;
    $this->app->instance(BahanStorage::class, $this->storage);
    Queue::fake();

    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Siti']);

    $this->kuantan = DB::table('daerah')->where('nama', 'Kuantan')->value('id');
    $this->topik = DB::table('kategori_bahan')->where('nama', 'Kosmetik')->value('id');

    $this->payload = fn (array $over = []) => array_replace_recursive([
        'tajuk' => 'Poster Kosmetik Selamat',
        'jenis' => 'gambar',
        'keterangan' => 'Gambar booth',
        'tarikh' => '2026-12-01',
        'daerahId' => $this->kuantan,
        'tempat' => 'East Coast Mall',
        'pegawaiIds' => [$this->siti->id],
        'kategoriIds' => [$this->topik],
        'fail' => ['nama' => 'IMG_0001.jpg', 'saiz' => strlen(jpegBytes()), 'mime' => 'image/jpeg'],
    ], $over);

    /** Upload penuh (satu bahagian) → status menunggu. */
    $this->upload = function (User $as, array $over = [], ?string $bytes = null) {
        $bytes ??= jpegBytes();
        $over['fail'] = array_merge($over['fail'] ?? [], ['saiz' => strlen($bytes)]);
        $res = $this->actingAs($as)->postJson('/api/bahan', ($this->payload)($over))->assertCreated();
        $id = $res->json('data.id');
        $this->storage->put(Bahan::findOrFail($id)->storage_key, $bytes);
        $this->actingAs($as)->postJson("/api/bahan/{$id}/upload/selesai")->assertOk();

        return $id;
    };
});

it('pegawai muat naik gambar (sekali gus) → menunggu kelulusan + thumbnail dijadualkan', function () {
    $bytes = jpegBytes();
    $res = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => strlen($bytes)]]))->assertCreated();
    $res->assertJsonPath('data.status', 'draf')
        ->assertJsonPath('upload.mod', 'tunggal')
        ->assertJsonPath('data.kategori.0.nama', 'Kosmetik')
        ->assertJsonPath('data.pegawai.0.name', 'Siti');
    $id = $res->json('data.id');
    $bahan = Bahan::findOrFail($id);
    expect($bahan->storage_key)->toBe("cpf-pahang/bahan/{$id}/asal.jpg");

    // Belum dimuat naik → tak boleh lengkapkan
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/selesai")->assertStatus(409);

    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/url")->assertOk()->assertJsonPath('data.0.bahagian', 1);
    $this->storage->put($bahan->storage_key, $bytes);
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/selesai")->assertOk()
        ->assertJsonPath('data.status', 'menunggu')
        ->assertJsonPath('data.media.status', 'menunggu');

    Queue::assertPushed(ProsesMediaBahan::class, fn ($job) => $job->bahanId === $id);
    expect(AuditLog::where('tindakan', 'bahan.muat_naik')->count())->toBe(1);
});

it('video besar dimuat naik secara multipart dan boleh disambung', function () {
    config(['bahan.saiz_bahagian' => 1024]);
    $bytes = mp4Bytes(2500);
    $res = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)([
        'jenis' => 'video', 'fail' => ['nama' => 'booth.mp4', 'saiz' => 2500, 'mime' => 'video/mp4'],
    ]))->assertCreated();
    $res->assertJsonPath('upload.mod', 'multipart')->assertJsonPath('upload.bilBahagian', 3);
    $id = $res->json('data.id');
    $uploadId = Bahan::findOrFail($id)->upload_id;

    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/url", ['bahagian' => [1, 2, 3]])
        ->assertOk()->assertJsonCount(3, 'data');
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/url", ['bahagian' => [4]])->assertUnprocessable();

    // Sambungan terputus selepas bahagian 1
    $this->storage->putPart($uploadId, 1, substr($bytes, 0, 1024));
    $this->actingAs($this->ali)->getJson("/api/bahan/{$id}/upload")->assertOk()
        ->assertJsonCount(1, 'selesai')->assertJsonPath('selesai.0.bahagian', 1);
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/selesai")->assertStatus(409)
        ->assertJsonPath('error', 'upload_incomplete');

    // Sambung semula: bahagian 2 & 3
    $this->storage->putPart($uploadId, 3, substr($bytes, 2048));
    $this->storage->putPart($uploadId, 2, substr($bytes, 1024, 1024));
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/selesai")->assertOk()
        ->assertJsonPath('data.status', 'menunggu');
    expect($this->storage->objects[Bahan::findOrFail($id)->storage_key])->toBe($bytes);
    expect(Bahan::findOrFail($id)->upload_id)->toBeNull();
});

it('validasi: jenis fail, had saiz, topik wajib, event mesti diluluskan', function () {
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['mime' => 'application/x-msdownload']]))
        ->assertUnprocessable()->assertJsonValidationErrors(['fail.mime']);

    config(['bahan.had_saiz.gambar' => 1000]);
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => 5000]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['fail.saiz']);

    $this->actingAs($this->ali)->postJson('/api/bahan', array_merge(($this->payload)(), ['kategoriIds' => []]))
        ->assertUnprocessable()->assertJsonValidationErrors(['kategoriIds']);

    $cadangan = Event::create([
        'cawangan_id' => 'cpf-pahang', 'nama' => 'Belum lulus', 'jenis_event_id' => DB::table('jenis_event')->value('id'),
        'mula' => now(), 'tamat' => now()->addHour(), 'daerah_id' => $this->kuantan, 'tempat' => 'X',
        'status' => EventStatus::Cadangan, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
    ]);
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['eventId' => $cadangan->id]))
        ->assertUnprocessable()->assertJsonValidationErrors(['eventId']);

    expect(Bahan::count())->toBe(0);
});

it('fail yang menyamar (kandungan bukan gambar) ditolak dan dibuang', function () {
    $html = '<html><script>alert(1)</script></html>';
    $res = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => strlen($html)]]))->assertCreated();
    $id = $res->json('data.id');
    $key = Bahan::findOrFail($id)->storage_key;
    $this->storage->put($key, $html);

    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/upload/selesai")->assertUnprocessable()
        ->assertJsonPath('error', 'invalid_file');
    expect(Bahan::withTrashed()->find($id))->toBeNull();
    expect($this->storage->objects)->not->toHaveKey($key);
});

it('bahan menunggu/ditolak hanya dilihat pemuat naik dan penyelaras', function () {
    $id = ($this->upload)($this->ali);

    $this->actingAs($this->ali)->getJson("/api/bahan/{$id}")->assertOk()->assertJsonPath('data.kebenaran.semak', false);
    $this->actingAs($this->penyelaras)->getJson("/api/bahan/{$id}")->assertOk()->assertJsonPath('data.kebenaran.semak', true);
    // Pegawai terlibat pun tidak nampak sebelum diluluskan
    $this->actingAs($this->siti)->getJson("/api/bahan/{$id}")->assertNotFound();
    $this->actingAs($this->siti)->getJson("/api/bahan/{$id}/muat-turun")->assertNotFound();
    $this->actingAs($this->siti)->getJson('/api/bahan')->assertOk()->assertJsonPath('total', 0);
    $this->actingAs($this->penyelaras)->getJson('/api/bahan?status=menunggu')->assertOk()->assertJsonPath('total', 1);

    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/lulus")->assertOk()->assertJsonPath('data.status', 'diluluskan');

    $this->actingAs($this->siti)->getJson("/api/bahan/{$id}")->assertOk()
        ->assertJsonPath('data.kebenaran.muatTurun', true)
        ->assertJsonPath('data.kebenaran.edit', false);
    $this->actingAs($this->siti)->getJson('/api/bahan')->assertOk()->assertJsonPath('total', 1);

    $res = $this->actingAs($this->siti)->get("/api/bahan/{$id}/muat-turun");
    $res->assertRedirect();
    expect($res->headers->get('Location'))->toContain('X-Amz-Signature')->toContain('dl=');

    $b = Bahan::findOrFail($id);
    expect($b->bil_muat_turun)->toBe(1)->and($b->bil_paparan)->toBe(1);
    expect(DB::table('bahan_akses')->where('bahan_id', $id)->count())->toBe(2);
});

it('hanya penyelaras boleh lulus/tolak; ditolak → disunting → menunggu semula', function () {
    $id = ($this->upload)($this->ali);

    $this->actingAs($this->siti)->postJson("/api/bahan/{$id}/lulus")->assertNotFound();
    $this->actingAs($this->ali)->postJson("/api/bahan/{$id}/lulus")->assertForbidden();
    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/tolak")->assertUnprocessable()->assertJsonValidationErrors(['sebab']);
    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/tolak", ['sebab' => 'Wajah orang awam jelas'])->assertOk()
        ->assertJsonPath('data.status', 'ditolak')->assertJsonPath('data.sebab', 'Wajah orang awam jelas');
    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/lulus")->assertStatus(409);

    $edit = collect(($this->payload)(['tajuk' => 'Booth (kabur)', 'kebenaranGambar' => true]))->except(['jenis', 'fail'])->all();
    $this->actingAs($this->ali)->putJson("/api/bahan/{$id}", $edit)->assertOk()
        ->assertJsonPath('data.status', 'menunggu')
        ->assertJsonPath('data.sebab', null)
        ->assertJsonPath('data.tajuk', 'Booth (kabur)')
        ->assertJsonPath('data.kebenaranGambar', true);

    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/lulus")->assertOk();
    // Selepas lulus, pemuat naik tak boleh sunting lagi
    $this->actingAs($this->ali)->putJson("/api/bahan/{$id}", $edit)->assertForbidden();
    expect(AuditLog::whereIn('tindakan', ['bahan.tolak', 'bahan.lulus', 'bahan.kemaskini'])->count())->toBe(3);
});

it('padam: pemuat naik sebelum lulus, penyelaras bila-bila masa', function () {
    $a = ($this->upload)($this->ali);
    $b = ($this->upload)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$b}/lulus")->assertOk();

    $this->actingAs($this->ali)->deleteJson("/api/bahan/{$a}")->assertOk();
    $this->actingAs($this->ali)->deleteJson("/api/bahan/{$b}")->assertForbidden();
    $this->actingAs($this->siti)->deleteJson("/api/bahan/{$b}")->assertForbidden();
    $this->actingAs($this->penyelaras)->deleteJson("/api/bahan/{$b}")->assertOk();

    expect(Bahan::count())->toBe(0)->and(Bahan::withTrashed()->count())->toBe(2);
});

it('draf hanya boleh diurus pemiliknya; batal upload membuang semuanya', function () {
    config(['bahan.saiz_bahagian' => 1024]);
    $res = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)([
        'jenis' => 'video', 'fail' => ['nama' => 'v.mp4', 'saiz' => 3000, 'mime' => 'video/mp4'],
    ]))->assertCreated();
    $id = $res->json('data.id');

    $this->actingAs($this->siti)->getJson("/api/bahan/{$id}/upload")->assertNotFound();
    $this->actingAs($this->siti)->postJson("/api/bahan/{$id}/upload/url", ['bahagian' => [1]])->assertNotFound();
    // Draf tidak muncul dalam galeri, walaupun untuk pemiliknya
    $this->actingAs($this->ali)->getJson('/api/bahan')->assertJsonPath('total', 0);

    $this->actingAs($this->ali)->deleteJson("/api/bahan/{$id}/upload")->assertOk();
    expect(Bahan::withTrashed()->find($id))->toBeNull()->and($this->storage->uploads)->toBe([]);
});

it('penapis galeri: jenis, topik, event, carian, tarikh', function () {
    $event = Event::create([
        'cawangan_id' => 'cpf-pahang', 'nama' => 'Pameran Hari Farmasi', 'jenis_event_id' => DB::table('jenis_event')->value('id'),
        'mula' => now()->subDays(3), 'tamat' => now()->subDays(3)->addHours(4), 'daerah_id' => $this->kuantan, 'tempat' => 'ECM',
        'status' => EventStatus::Diluluskan, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
    ]);
    $am = DB::table('kategori_bahan')->where('nama', 'Am')->value('id');
    $a = ($this->upload)($this->ali, ['eventId' => $event->id, 'tajuk' => 'Gambar booth']);
    $b = ($this->upload)($this->ali, ['tajuk' => 'Video iklan', 'jenis' => 'video', 'tarikh' => '2026-11-01', 'kategoriIds' => [$am],
        'fail' => ['nama' => 'x.mp4', 'mime' => 'video/mp4']], mp4Bytes(500));
    foreach ([$a, $b] as $id) {
        $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/lulus")->assertOk();
    }

    $ids = fn (string $qs) => collect($this->actingAs($this->siti)->getJson("/api/bahan?{$qs}")->assertOk()->json('data'))->pluck('id')->all();
    expect($ids('jenis=video'))->toBe([$b]);
    expect($ids("kategoriId={$am}"))->toBe([$b]);
    expect($ids("eventId={$event->id}"))->toBe([$a]);
    expect($ids('q=hari+farmasi'))->toBe([$a]);
    expect($ids('dari=2026-11-15'))->toBe([$a]);
    expect($ids("pegawaiId={$this->siti->id}"))->toHaveCount(2);
});

it('ZIP ikut event mengandungi semua bahan diluluskan sahaja', function () {
    $event = Event::create([
        'cawangan_id' => 'cpf-pahang', 'nama' => 'Ceramah Kosmetik', 'jenis_event_id' => DB::table('jenis_event')->value('id'),
        'mula' => now()->subDay(), 'tamat' => now()->subDay()->addHours(2), 'daerah_id' => $this->kuantan, 'tempat' => 'Dewan',
        'status' => EventStatus::Selesai, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
    ]);
    $this->actingAs($this->siti)->get("/api/events/{$event->id}/bahan.zip")->assertNotFound();

    $a = ($this->upload)($this->ali, ['eventId' => $event->id, 'tajuk' => 'Booth']);
    $b = ($this->upload)($this->ali, ['eventId' => $event->id, 'tajuk' => 'Booth']);
    ($this->upload)($this->ali, ['eventId' => $event->id, 'tajuk' => 'Belum lulus']);
    foreach ([$a, $b] as $id) {
        $this->actingAs($this->penyelaras)->postJson("/api/bahan/{$id}/lulus")->assertOk();
    }

    $res = $this->actingAs($this->siti)->get("/api/events/{$event->id}/bahan.zip");
    $res->assertOk()->assertHeader('Content-Type', 'application/zip');
    $zip = $res->streamedContent();
    expect(substr($zip, 0, 2))->toBe('PK')
        ->and($zip)->toContain('Booth.jpg')
        ->and($zip)->toContain('Booth (2).jpg')
        ->and($zip)->not->toContain('Belum lulus');
    expect(AuditLog::where('tindakan', 'bahan.zip')->count())->toBe(1);
});

it('worker menjana thumbnail gambar', function () {
    $id = ($this->upload)($this->ali, [], jpegBytes(1600, 1200));
    (new ProsesMediaBahan($id))->handle($this->storage);

    $b = Bahan::findOrFail($id);
    expect($b->media_status)->toBe('siap')
        ->and($b->lebar)->toBe(1600)->and($b->tinggi)->toBe(1200)
        ->and($b->thumbnail_key)->toBe("cpf-pahang/bahan/{$id}/thumb.jpg");
    [$w, $h] = getimagesizefromstring($this->storage->objects[$b->thumbnail_key]);
    expect([$w, $h])->toBe([800, 600]);
    $this->actingAs($this->ali)->getJson("/api/bahan/{$id}")->assertJsonPath('data.thumbnailUrl', fn ($u) => str_contains($u, 'thumb.jpg'));
});

it('worker menjana poster frame & preview video (FFmpeg)', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'vid').'.mov';
    exec('ffmpeg -hide_banner -loglevel error -y -f lavfi -i testsrc=size=1280x720:rate=10 -t 3 -c:v mpeg4 '.escapeshellarg($tmp), $o, $code);
    if ($code !== 0) {
        $this->markTestSkipped('FFmpeg tiada dalam persekitaran ini.');
    }
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    $id = ($this->upload)($this->ali, ['jenis' => 'video', 'fail' => ['nama' => 'klip.mov', 'mime' => 'video/quicktime']], $bytes);

    (new ProsesMediaBahan($id))->handle($this->storage);

    $b = Bahan::findOrFail($id);
    expect($b->media_status)->toBe('siap')
        ->and($b->lebar)->toBe(1280)->and($b->tinggi)->toBe(720)
        ->and((float) $b->durasi)->toBeGreaterThan(2.5)
        ->and($b->thumbnail_key)->toEndWith('poster.jpg')
        ->and($b->preview_key)->toEndWith('preview.mp4'); // mpeg4 bukan H.264 → preview dijana
    expect(substr($this->storage->objects[$b->preview_key], 4, 4))->toBe('ftyp');
});

it('draf lama dibuang oleh penjadual', function () {
    config(['bahan.saiz_bahagian' => 1024]);
    $id = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)([
        'jenis' => 'video', 'fail' => ['nama' => 'v.mp4', 'saiz' => 3000, 'mime' => 'video/mp4'],
    ]))->assertCreated()->json('data.id');
    $baru = $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)())->assertCreated()->json('data.id');
    Bahan::whereKey($id)->update(['created_at' => now()->subDays(4)]);

    $this->artisan('bahan:bersih-draf')->assertSuccessful();
    expect(Bahan::withTrashed()->pluck('id')->all())->toBe([$baru]);
});

it('tetapan upload: had saiz & jenis fail', function () {
    $this->actingAs($this->ali)->getJson('/api/bahan/tetapan')->assertOk()
        ->assertJsonPath('data.video.hadSaiz', 2048 * 1024 * 1024)
        ->assertJsonPath('data.gambar.mime.image/jpeg', 'jpg');
});

it('kuota storan: muat naik ditolak bila jumlah (bucket fail + backup + draf) melebihi had', function () {
    config(['bahan.kuota_gb' => 10_000 / 1024 ** 3, 'bahan.backup_bucket' => 'backup']); // had 10,000 bait
    $this->storage->put('lama.jpg', str_repeat('x', 4000));
    $this->storage->saizBucketLain['backup'] = 2000;
    KuotaStoran::lupakan();

    // 4000 + 2000 + 5000 > 10,000
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => 5000]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['fail.saiz'])
        ->assertSee('Storan platform hampir penuh');

    // 3000 muat; draf yang sedang dimuat naik dikira sebagai tempahan
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => 3000]]))->assertCreated();
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => 2000]]))
        ->assertUnprocessable()->assertJsonValidationErrors(['fail.saiz']);

    // Ringkasan: penyelaras sahaja
    $this->actingAs($this->ali)->getJson('/api/storan')->assertForbidden();
    $this->actingAs($this->penyelaras)->getJson('/api/storan')->assertOk()
        ->assertJsonPath('data.guna', 6000)->assertJsonPath('data.tempahan', 3000)
        ->assertJsonPath('data.had', 10_000)->assertJsonPath('data.peratus', 90);

    // Tiada had (lalai)
    config(['bahan.kuota_gb' => 0]);
    $this->actingAs($this->ali)->postJson('/api/bahan', ($this->payload)(['fail' => ['saiz' => 5000]]))->assertCreated();
});
