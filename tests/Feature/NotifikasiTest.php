<?php

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\Event;
use App\Models\Pinjaman;
use App\Models\User;
use App\Notifications\KeputusanSemakan;
use App\Notifications\LaporanTertunggak;
use App\Notifications\PeringatanEvent;
use App\Notifications\PinjamanLewat;
use App\Notifications\TugasanEvent;
use Database\Seeders\ReferenceSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-09 00:30:00'); // Rabu 08:30 MYT
    $this->seed(ReferenceSeeder::class);
    $this->penyelaras = User::factory()->withRoles(Role::Penyelaras, Role::Pegawai)->create(['name' => 'Penyelaras']);
    $this->stor = User::factory()->withRoles(Role::PengurusStor, Role::Pegawai)->create(['name' => 'Stor']);
    $this->ali = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Ali']);
    $this->siti = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Siti']);
    $this->abu = User::factory()->withRoles(Role::Pegawai)->create(['name' => 'Abu']);

    $this->event = fn (User $as, array $over = []) => $this->actingAs($as)->postJson('/api/events', array_merge([
        'nama' => 'Pameran Kenali Ubat Anda',
        'jenisEventId' => DB::table('jenis_event')->value('id'),
        'mula' => '2026-12-10T09:00:00+08:00',
        'tamat' => '2026-12-10T13:00:00+08:00',
        'daerahId' => DB::table('daerah')->value('id'),
        'tempat' => 'East Coast Mall',
        'picId' => $this->ali->id,
        'pegawaiIds' => [$this->siti->id],
    ], $over))->assertCreated()->json('data');
});

it('penugasan PIC & pegawai: dihantar kepada yang baru sahaja, bukan pelaku', function () {
    $e = ($this->event)($this->ali);
    // Ali (pencipta & PIC) tidak dimaklumkan diri sendiri; Siti dimaklumkan
    Notification::assertNotSentTo($this->ali, TugasanEvent::class);
    Notification::assertSentTo($this->siti, TugasanEvent::class, fn (TugasanEvent $n) => ! $n->pic);

    // Penyelaras tambah Abu & tukar PIC ke Siti → Siti (PIC) dan Abu (pegawai) dimaklumkan
    Notification::fake();
    $this->actingAs($this->ali)->putJson("/api/events/{$e['id']}", [
        'nama' => $e['nama'], 'jenisEventId' => $e['jenisEvent']['id'], 'mula' => $e['mula'], 'tamat' => $e['tamat'],
        'daerahId' => $e['daerah']['id'], 'tempat' => 'East Coast Mall',
        'picId' => $this->siti->id, 'pegawaiIds' => [$this->abu->id, $this->ali->id],
    ])->assertOk();
    Notification::assertSentTo($this->siti, TugasanEvent::class, fn (TugasanEvent $n) => $n->pic);
    Notification::assertSentTo($this->abu, TugasanEvent::class, fn (TugasanEvent $n) => ! $n->pic);
    Notification::assertNotSentTo($this->ali, TugasanEvent::class);

    // Emel boleh dijana (BM, pautan ke frontend)
    $mail = (new TugasanEvent(Event::find($e['id']), true))->toMail($this->siti);
    expect($mail->subject)->toContain('Anda PIC: Pameran Kenali Ubat Anda');
    expect($mail->actionUrl)->toBe(config('app.frontend_url')."/event/{$e['id']}");
    expect(implode(' ', $mail->introLines))->toContain('10 Dis 2026, 9:00 pagi – 1:00 petang');
});

it('keputusan kelulusan event & pinjaman kepada pemohon', function () {
    $e = ($this->event)($this->ali);
    $this->actingAs($this->penyelaras)->postJson("/api/events/{$e['id']}/tolak", ['sebab' => 'Tarikh bertembung'])->assertOk();
    Notification::assertSentTo($this->ali, KeputusanSemakan::class, fn (KeputusanSemakan $n) => ! $n->lulus && $n->sebab === 'Tarikh bertembung' && $n->jenis === 'event');
    $mail = Notification::sent($this->ali, KeputusanSemakan::class)->first()->toMail($this->ali);
    expect($mail->subject)->toContain('ditolak');
    expect(implode(' ', $mail->introLines))->toContain('Sebab: Tarikh bertembung');

    $kat = DB::table('kategori_inventori')->value('id');
    $item = $this->actingAs($this->stor)->postJson('/api/inventori', ['nama' => 'TV', 'kategoriId' => $kat, 'jenis' => 'berunit', 'kuantiti' => 1])->json('data');
    $p = $this->actingAs($this->abu)->postJson('/api/pinjaman', [
        'tujuan' => 'Ceramah', 'tarikhAmbil' => '2026-12-10', 'tarikhPulang' => '2026-12-11', 'item' => [['itemId' => $item['id'], 'kuantiti' => 1]],
    ])->assertCreated()->json('data');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/lulus")->assertOk();
    Notification::assertSentTo($this->abu, KeputusanSemakan::class, fn (KeputusanSemakan $n) => $n->lulus && $n->jenis === 'pinjaman');
});

it('peringatan event H-3 & H-1 dan laporan tertunggak, sekali sahaja setiap tempoh', function () {
    $esok = ($this->event)($this->ali); // 10 Dis = esok
    $lusa3 = ($this->event)($this->ali, ['nama' => 'Ceramah Sekolah', 'mula' => '2026-12-12T09:00:00+08:00', 'tamat' => '2026-12-12T12:00:00+08:00']);
    $cadangan = ($this->event)($this->ali, ['nama' => 'Belum lulus']);
    foreach ([$esok, $lusa3] as $e) {
        $this->actingAs($this->penyelaras)->postJson("/api/events/{$e['id']}/lulus")->assertOk();
    }
    Notification::fake();

    Artisan::call('notifikasi:harian');
    Notification::assertSentTo($this->ali, PeringatanEvent::class, fn (PeringatanEvent $n) => $n->event->id === $esok['id'] && $n->hari === 1);
    Notification::assertSentTo($this->siti, PeringatanEvent::class, fn (PeringatanEvent $n) => $n->event->id === $lusa3['id'] && $n->hari === 3);
    Notification::assertNotSentTo($this->ali, PeringatanEvent::class, fn (PeringatanEvent $n) => $n->event->id === $cadangan['id']);
    Notification::assertCount(4);

    Artisan::call('notifikasi:harian'); // dijalankan semula → tiada pendua
    Notification::assertCount(4);

    // 11 Dis: event semalam belum ada laporan → PIC dimaklumkan
    Notification::fake();
    Carbon::setTestNow('2026-12-11 00:30:00');
    Artisan::call('notifikasi:harian');
    Notification::assertSentTo($this->ali, LaporanTertunggak::class, fn (LaporanTertunggak $n) => $n->event->id === $esok['id'] && $n->hari === 1);
    Notification::assertNotSentTo($this->siti, LaporanTertunggak::class);
    Carbon::setTestNow('2026-12-15 00:30:00');
    Artisan::call('notifikasi:harian');
    expect(Notification::sent($this->ali, LaporanTertunggak::class)->filter(fn ($n) => $n->event->id === $esok['id']))->toHaveCount(1);
    Carbon::setTestNow('2026-12-18 00:30:00'); // hari ke-8 → peringatan minggu kedua
    Artisan::call('notifikasi:harian');
    expect(Notification::sent($this->ali, LaporanTertunggak::class)->filter(fn ($n) => $n->event->id === $esok['id']))->toHaveCount(2);
});

it('pinjaman lewat: pemohon & pengurus stor dimaklumkan, ulang setiap 3 hari; pengguna nyahaktif tidak', function () {
    $stor2 = User::factory()->withRoles(Role::PengurusStor)->create(['status' => UserStatus::Nyahaktif]);
    $kat = DB::table('kategori_inventori')->value('id');
    $tv = $this->actingAs($this->stor)->postJson('/api/inventori', ['nama' => 'TV', 'kategoriId' => $kat, 'jenis' => 'berunit', 'kuantiti' => 1])->json('data');
    $p = $this->actingAs($this->abu)->postJson('/api/pinjaman', [
        'tujuan' => 'Ceramah', 'tarikhAmbil' => '2026-12-09', 'tarikhPulang' => '2026-12-10', 'item' => [['itemId' => $tv['id'], 'kuantiti' => 1]],
    ])->json('data');
    $this->actingAs($this->penyelaras)->postJson("/api/pinjaman/{$p['id']}/lulus");
    $this->actingAs($this->stor)->postJson("/api/pinjaman/{$p['id']}/keluar", ['unitIds' => [$tv['units'][0]['id']], 'pukal' => []])->assertOk();
    Notification::fake();

    Carbon::setTestNow('2026-12-10 16:30:00'); // 11 Dis 00:30 MYT
    Artisan::call('pinjaman:semak-lewat');
    expect(Pinjaman::find($p['id'])->status->value)->toBe('lewat');
    Notification::assertSentTo($this->abu, PinjamanLewat::class, fn (PinjamanLewat $n) => ! $n->untukStor && $n->hari === 1);
    Notification::assertSentTo($this->stor, PinjamanLewat::class, fn (PinjamanLewat $n) => $n->untukStor);
    Notification::assertNotSentTo($stor2, PinjamanLewat::class);
    Notification::assertCount(2);

    Artisan::call('pinjaman:semak-lewat'); // setiap jam → tiada pendua
    Carbon::setTestNow('2026-12-12 16:30:00');
    Artisan::call('pinjaman:semak-lewat');
    Notification::assertCount(2);
    Carbon::setTestNow('2026-12-13 16:30:00'); // hari ke-4 → ulangan
    Artisan::call('notifikasi:harian');
    Notification::assertCount(4);

    $mail = Notification::sent($this->abu, PinjamanLewat::class)->last()->toMail($this->abu);
    expect($mail->subject)->toBe("[Bahan Kesedaran CPF] Pinjaman {$p['kod']} lewat 4 hari");
    expect(implode("\n", $mail->introLines))->toContain('• TV');
});
