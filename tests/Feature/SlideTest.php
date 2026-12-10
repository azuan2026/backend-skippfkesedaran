<?php

use App\Enums\BahanStatus;
use App\Enums\EventStatus;
use App\Enums\Role;
use App\Jobs\JanaSlide;
use App\Models\Bahan;
use App\Models\Event;
use App\Models\SlideJob;
use App\Models\User;
use App\Notifications\SlideSiap;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use App\Services\PenjanaSlide;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\ImageManager;
use Tests\Fakes\FakeBahanStorage;

beforeEach(function () {
    $this->seed(ReferenceSeeder::class);
    $this->storage = new FakeBahanStorage;
    $this->app->instance(BahanStorage::class, $this->storage);
    Queue::fake();
    Notification::fake();
    $this->admin = User::factory()->withRoles(Role::Superadmin)->create();
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->abu = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Abu']);
    $jenis = DB::table('jenis_event')->pluck('id', 'nama');
    $daerah = DB::table('daerah')->pluck('id', 'nama');

    $this->event = function (string $nama, string $mulaMyt, EventStatus $status = EventStatus::Selesai, string $j = 'Pameran', string $d = 'Kuantan') use ($jenis, $daerah) {
        $mula = Carbon::parse($mulaMyt, 'Asia/Kuala_Lumpur')->utc();
        $e = Event::create([
            'cawangan_id' => 'cpf-pahang', 'nama' => $nama, 'jenis_event_id' => $jenis[$j],
            'mula' => $mula, 'tamat' => $mula->copy()->addHours(3), 'daerah_id' => $daerah[$d], 'tempat' => 'Dewan Orang Ramai',
            'status' => $status, 'pic_id' => $this->ali->id, 'dicipta_oleh' => $this->ali->id,
        ]);
        $e->pegawai()->attach($this->ali->id);
        if ($status === EventStatus::Selesai) {
            DB::table('event_laporan')->insert(['event_id' => $e->id, 'peserta_sebenar' => 120, 'ringkasan' => 'Program berjalan lancar.', 'dihantar_oleh' => $this->ali->id, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $e;
    };
    $this->gambar = function (Event $e, int $i, string $jenis = 'gambar', string $mime = 'image/jpeg', ?string $data = null) use ($daerah) {
        $key = "bahan/{$e->id}/{$i}";
        $this->storage->objects[$key] = $data ?? (string) (new ImageManager(new Driver))->createImage(2400, 1600)->fill(sprintf('%06x', 0x103050 * ($i + 1) % 0xFFFFFF))->encode(new JpegEncoder(quality: 70));
        if ($jenis === 'video') {
            $this->storage->objects["{$key}-poster"] = (string) (new ImageManager(new Driver))->createImage(640, 360)->fill('336699')->encode(new JpegEncoder);
        }

        return Bahan::create([
            'cawangan_id' => 'cpf-pahang', 'tajuk' => "Bahan {$i}", 'jenis' => $jenis, 'tarikh' => '2026-11-10', 'event_id' => $e->id,
            'daerah_id' => $daerah['Kuantan'], 'status' => BahanStatus::Diluluskan, 'storage_key' => $key, 'nama_fail' => "f{$i}",
            'mime' => $mime, 'saiz' => strlen($this->storage->objects[$key]), 'media_status' => 'siap',
            'thumbnail_key' => $jenis === 'video' ? "{$key}-poster" : null,
            'dimuat_naik_oleh' => $this->ali->id, 'dihantar_pada' => now(),
        ]);
    };
});

function jalankanSlide(string $id): SlideJob
{
    (new JanaSlide($id))->handle(app(PenjanaSlide::class), app(BahanStorage::class));

    return SlideJob::findOrFail($id);
}

/** @return array<string, string> nama fail → kandungan */
function bukaPptx(string $data): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'pptx');
    file_put_contents($tmp, $data);
    $zip = new ZipArchive;
    expect($zip->open($tmp))->toBeTrue();
    $out = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string) $zip->getNameIndex($i);
        $out[$n] = (string) $zip->getFromName($n);
    }
    $zip->close();
    unlink($tmp);

    return $out;
}

it('laporan bulanan ≥ 10 event dijana < 1 minit: tajuk, carta native, slide event & galeri', function () {
    $events = collect(range(1, 12))->map(fn ($i) => ($this->event)("Pameran Farmasi {$i}", sprintf('2026-11-%02d 09:00', $i), d: $i % 2 ? 'Kuantan' : 'Bentong'));
    foreach ($events as $n => $e) {
        foreach (range(1, $n === 0 ? 7 : 3) as $i) {
            ($this->gambar)($e, $n * 10 + $i);
        }
    }
    ($this->event)('Belum lapor', '2026-11-20 09:00', EventStatus::Diluluskan); // mod julat: Selesai sahaja
    ($this->event)('Bulan lain', '2026-10-20 09:00');

    $res = $this->actingAs($this->ali)->postJson('/api/slide', [
        'tajuk' => 'Laporan Aktiviti Kesedaran November 2026', 'mod' => 'julat', 'dari' => '2026-11-01', 'hingga' => '2026-11-30',
    ])->assertStatus(202);
    Queue::assertPushed(JanaSlide::class);

    $mula = microtime(true);
    $job = jalankanSlide($res->json('data.id'));
    $saat = microtime(true) - $mula;

    expect($job->status)->toBe('siap', (string) $job->ralat)
        ->and($saat)->toBeLessThan(60)
        ->and($job->parameter['eventIds'])->toHaveCount(12)
        // tajuk + ringkasan + senarai (2 halaman) + 12 event + penutup (pilihan automatik: 4 gambar setiap event)
        ->and($job->bilangan_slide)->toBe(17);
    $files = bukaPptx($this->storage->objects[$job->output_key]);
    expect(collect($files)->keys()->filter(fn ($k) => str_starts_with($k, 'ppt/charts/chart'))->count())->toBe(2);
    $slides = collect($files)->filter(fn ($v, $k) => preg_match('#^ppt/slides/slide\d+\.xml$#', $k));
    expect($slides)->toHaveCount(17);
    $semua = $slides->implode('');
    expect($semua)->toContain('Laporan Aktiviti Kesedaran November 2026')
        ->toContain('Pameran Farmasi 12')->toContain('Dewan Orang Ramai, Bentong')->not->toContain('Belum lapor')->not->toContain('Bulan lain');
    // Semua XML sah (PowerPoint menolak pakej dengan XML rosak)
    foreach ($files as $nama => $isi) {
        if (str_ends_with($nama, '.xml') || str_ends_with($nama, '.rels')) {
            expect(@simplexml_load_string($isi))->not->toBeFalse("XML rosak: {$nama}");
        }
    }
    // Gambar dikecilkan (≤ 1600px), bukan fail asal 2400px
    $img = collect($files)->first(fn ($v, $k) => str_starts_with($k, 'ppt/media/') && str_ends_with($k, '.jpg'));
    expect(getimagesizefromstring($img)[0])->toBeLessThanOrEqual(1600);

    Notification::assertSentTo($this->ali, SlideSiap::class);
    $dl = $this->actingAs($this->ali)->getJson("/api/slide/{$job->id}/muat-turun")->assertOk();
    expect($dl->json('namaFail'))->toBe('Laporan Aktiviti Kesedaran November 2026.pptx');
    // Pengguna lain tak boleh lihat/muat turun
    $this->actingAs($this->abu)->getJson("/api/slide/{$job->id}/muat-turun")->assertNotFound();
    $this->actingAs($this->abu)->getJson('/api/slide')->assertOk()->assertJsonCount(0, 'data');
});

it('pilih event & gambar tertentu; video kecil dibenam dengan poster, video besar jadi pautan', function () {
    $e = ($this->event)('Ceramah Ubat Tradisional', '2026-11-05 09:00', EventStatus::Diluluskan, 'Ceramah');
    $g1 = ($this->gambar)($e, 1);
    $g2 = ($this->gambar)($e, 2);
    $v = ($this->gambar)($e, 3, 'video', 'video/mp4', str_repeat("\0", 2048));
    $besar = ($this->gambar)($e, 4, 'video', 'video/mp4', str_repeat("\0", 1024));
    Bahan::whereKey($besar->id)->update(['saiz' => 80 * 1024 * 1024]);
    $cadangan = ($this->event)('Cadangan', '2026-11-06 09:00', EventStatus::Cadangan);

    $calon = $this->actingAs($this->ali)->postJson('/api/slide/calon', ['mod' => 'event', 'eventIds' => [$e->id]])->assertOk();
    expect($calon->json('data.0.media'))->toHaveCount(4)
        ->and(collect($calon->json('data.0.media'))->firstWhere('id', $v->id)['bolehBenam'])->toBeTrue()
        ->and(collect($calon->json('data.0.media'))->firstWhere('id', $besar->id)['bolehBenam'])->toBeFalse();

    $res = $this->actingAs($this->ali)->postJson('/api/slide', [
        'tajuk' => 'Ceramah', 'mod' => 'event', 'eventIds' => [$e->id], 'bahanIds' => [$g2->id, $v->id, $besar->id],
    ])->assertStatus(202);
    $job = jalankanSlide($res->json('data.id'));
    expect($job->status)->toBe('siap', (string) $job->ralat)
        ->and($job->bilangan_slide)->toBe(5); // tajuk + event + 2 video + penutup (tiada ringkasan/senarai untuk 1 event)

    $files = bukaPptx($this->storage->objects[$job->output_key]);
    expect(collect($files)->keys()->filter(fn ($k) => str_ends_with($k, '.mp4')))->toHaveCount(1);
    $videoSlide = collect($files)->first(fn ($x, $k) => preg_match('#^ppt/slides/slide\d+\.xml$#', $k) && str_contains($x, 'videoFile'));
    preg_match('#<a:blip r:embed="(rIdPoster\d+)"#', $videoSlide, $m);
    expect($m)->not->toBeEmpty();
    $rels = collect($files)->first(fn ($x, $k) => str_contains($k, '_rels/slide') && str_contains($x, $m[1]));
    expect($rels)->toMatch('#Id="'.$m[1].'"[^>]+Target="../media/poster-1\.jpg"#')
        ->and($files)->toHaveKey('ppt/media/poster-1.jpg');
    $semua = collect($files)->filter(fn ($x, $k) => str_starts_with($k, 'ppt/slides/slide'))->implode('');
    expect($semua)->toContain('Video melebihi 50 MB')->toContain("/bahan/{$besar->id}");
    // Gambar yang tidak dipilih tidak dimasukkan: 1 gambar dipilih (kolaj tajuk + panel event, dipotong berbeza) + 2 poster video
    expect(collect($files)->keys()->filter(fn ($k) => preg_match('#^ppt/media/.*\.(jpg|png)$#', $k)))->toHaveCount(4);

    // Event cadangan (belum diluluskan) tidak boleh dijadikan slide
    $this->actingAs($this->abu)->postJson('/api/slide', ['tajuk' => 'x', 'mod' => 'event', 'eventIds' => [$cadangan->id]])
        ->assertUnprocessable()->assertJsonValidationErrors('eventIds');
    unset($g1);
});

it('tema slide: superadmin urus warna & logo; pegawai hanya baca; tema digunakan dalam slide', function () {
    $this->actingAs($this->ali)->putJson('/api/slide/tema', ['warnaUtama' => '#112233', 'warnaAksen' => '#445566', 'organisasi' => 'X'])->assertForbidden();
    $this->actingAs($this->admin)->putJson('/api/slide/tema', ['warnaUtama' => 'merah', 'warnaAksen' => '#445566', 'organisasi' => 'X'])
        ->assertUnprocessable()->assertJsonValidationErrors('warnaUtama');
    $this->actingAs($this->admin)->putJson('/api/slide/tema', ['warnaUtama' => '#112233', 'warnaAksen' => '#445566', 'organisasi' => 'JKN Pahang'])
        ->assertOk()->assertJsonPath('data.warnaUtama', '#112233');
    $png = (string) (new ImageManager(new Driver))->createImage(300, 100)->fill('ff0000')->encode(new PngEncoder);
    $file = UploadedFile::fake()->createWithContent('logo.png', $png);
    $this->actingAs($this->admin)->post('/api/slide/tema/logo', ['logo' => $file], ['accept' => 'application/json'])->assertOk();
    $this->actingAs($this->ali)->getJson('/api/slide/tema')->assertOk()->assertJsonPath('data.organisasi', 'JKN Pahang')
        ->assertJsonPath('data.logoUrl', fn ($u) => is_string($u));

    $e = ($this->event)('Pameran', '2026-11-05 09:00');
    $res = $this->actingAs($this->ali)->postJson('/api/slide', ['tajuk' => 'T', 'mod' => 'event', 'eventIds' => [$e->id]])->assertStatus(202);
    $job = jalankanSlide($res->json('data.id'));
    $files = bukaPptx($this->storage->objects[$job->output_key]);
    expect($files['ppt/slides/slide1.xml'])->toContain('112233')->toContain('JKN PAHANG')->toContain('<p:pic>');
});

it('had serentak & pengesahan', function () {
    $e = ($this->event)('Pameran', '2026-11-05 09:00');
    $this->actingAs($this->ali)->postJson('/api/slide', ['mod' => 'event', 'eventIds' => [$e->id]])->assertJsonValidationErrors('tajuk');
    $this->actingAs($this->ali)->postJson('/api/slide', ['tajuk' => 'T', 'mod' => 'julat', 'dari' => '2026-11-30', 'hingga' => '2026-11-01'])->assertJsonValidationErrors('hingga');
    foreach (range(1, 3) as $_) {
        $this->actingAs($this->ali)->postJson('/api/slide', ['tajuk' => 'T', 'mod' => 'event', 'eventIds' => [$e->id]])->assertStatus(202);
    }
    $this->actingAs($this->ali)->postJson('/api/slide', ['tajuk' => 'T', 'mod' => 'event', 'eventIds' => [$e->id]])->assertStatus(429);
});

it('slide:bersih buang fail slide melebihi tempoh simpanan; slide tidak disimpan bila storan penuh', function () {
    $lama = SlideJob::create(['cawangan_id' => $this->ali->cawangan_id, 'user_id' => $this->ali->id, 'tajuk' => 'Lama', 'parameter' => [], 'status' => 'siap', 'output_key' => 'slide/lama.pptx']);
    $lama->forceFill(['created_at' => now()->subDays(31)])->save();
    $baru = SlideJob::create(['cawangan_id' => $this->ali->cawangan_id, 'user_id' => $this->ali->id, 'tajuk' => 'Baru', 'parameter' => [], 'status' => 'siap', 'output_key' => 'slide/baru.pptx']);
    $this->storage->objects += ['slide/lama.pptx' => 'x', 'slide/baru.pptx' => 'y'];

    $this->artisan('slide:bersih')->expectsOutput('1 slide lama dibuang.')->assertSuccessful();
    expect(SlideJob::find($lama->id))->toBeNull()->and(SlideJob::find($baru->id))->not->toBeNull();
    expect($this->storage->objects)->not->toHaveKey('slide/lama.pptx')->toHaveKey('slide/baru.pptx');

    // Storan penuh: job gagal dengan mesej jelas, tiada fail dimuat naik
    config(['bahan.kuota_gb' => 1 / 1024 ** 3]);
    KuotaStoran::lupakan();
    ($this->event)('Ceramah Kuantan', '2026-11-03 09:00');
    $id = $this->actingAs($this->ali)->postJson('/api/slide', ['mod' => 'julat', 'dari' => '2026-11-01', 'hingga' => '2026-11-30', 'tajuk' => 'Penuh'])->assertAccepted()->json('data.id');
    $job = jalankanSlide($id);
    expect($job->status)->toBe('gagal')->and($job->ralat)->toContain('Storan platform penuh')->and($job->output_key)->toBeNull();
});
