<?php

use App\Enums\BahanStatus;
use App\Enums\PinjamanStatus;
use App\Models\AuditLog;
use App\Models\Bahan;
use App\Models\Pinjaman;
use App\Models\SlideJob;
use App\Services\BahanStorage;
use App\Services\Pemberitahu;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
| Draf bahan yang upload-nya tidak disiapkan (cth. pengguna tutup pelayar) dibuang selepas
| config('bahan.draf_luput_jam'): batalkan multipart upload dan padam rekod.
*/
Artisan::command('bahan:bersih-draf', function (BahanStorage $storage) {
    $cutoff = now()->subHours((int) config('bahan.draf_luput_jam'));
    $n = 0;
    Bahan::query()->where('status', BahanStatus::Draf->value)->where('created_at', '<', $cutoff)
        ->each(function (Bahan $b) use ($storage, &$n) {
            if ($b->upload_id) {
                $storage->abortMultipart($b->storage_key, $b->upload_id);
            }
            $storage->delete([$b->storage_key]);
            $b->forceDelete();
            $n++;
        });
    $this->info("{$n} draf dibuang.");
})->purpose('Buang draf bahan yang upload-nya tidak siap');

/*
| Fail slide (.pptx) yang dijana dibuang selepas config('bahan.slide_simpan_hari') untuk jimat storan;
| pengguna boleh menjana semula bila-bila masa.
*/
Artisan::command('slide:bersih', function (BahanStorage $storage) {
    $n = 0;
    SlideJob::query()->where('created_at', '<', now()->subDays((int) config('bahan.slide_simpan_hari')))
        ->each(function (SlideJob $j) use ($storage, &$n) {
            $storage->delete([$j->output_key]);
            $j->delete();
            $n++;
        });
    $this->info("{$n} slide lama dibuang.");
})->purpose('Buang fail slide yang dijana melebihi tempoh simpanan');

Artisan::command('bahan:sedia-bucket {--origin=* : Origin frontend dibenarkan (lalai FRONTEND_URL)}', function (BahanStorage $storage) {
    $origins = $this->option('origin') ?: [rtrim((string) config('app.frontend_url'), '/')];
    $created = $storage->ensureBucket(array_values(array_filter($origins)));
    $this->info(($created ? 'Bucket dicipta. ' : 'Bucket sedia ada. ').'CORS: '.implode(', ', $origins));
})->purpose('Cipta bucket fail bahan & tetapkan CORS');

/*
| Pinjaman yang barangnya masih di luar selepas tarikh pulang → Lewat.
| Pemohon & Pengurus Stor dimaklumkan melalui emel.
*/
Artisan::command('pinjaman:semak-lewat', function () {
    $today = now('Asia/Kuala_Lumpur')->toDateString();
    $n = 0;
    Pinjaman::query()->where('status', PinjamanStatus::Dikeluarkan->value)->where('tarikh_pulang', '<', $today)
        ->each(function (Pinjaman $p) use (&$n) {
            $p->update(['status' => PinjamanStatus::Lewat, 'lewat_pada' => now()]);
            AuditLog::record(null, 'pinjaman.lewat', 'pinjaman', $p->id, ['kod' => $p->kod, 'tarikhPulang' => $p->tarikh_pulang->toDateString()]);
            $n++;
        });
    $sent = app(Pemberitahu::class)->pinjamanLewat();
    $this->info("{$n} pinjaman ditanda lewat. {$sent} emel dihantar.");
})->purpose('Tanda pinjaman lewat dipulangkan & maklumkan pemohon/Pengurus Stor');

/*
| Bilangan job belum selesai (semua connection queue guna jadual `jobs`). Worker Cloudflare
| menyemak ini supaya container tidak ditidurkan semasa job (cth. proses video) masih berjalan.
*/
Artisan::command('antrian:baki', function () {
    $this->line((string) DB::table((string) config('queue.connections.database.table', 'jobs'))->count());
})->purpose('Bilangan job queue yang belum selesai');

Artisan::command('notifikasi:harian', function (Pemberitahu $p) {
    $r = $p->harian();
    $this->info("Peringatan event: {$r['peringatan']}, laporan tertunggak: {$r['laporan']}, pinjaman lewat: {$r['pinjaman']}.");
})->purpose('Emel peringatan event, laporan tertunggak & pinjaman lewat');

Schedule::command('bahan:bersih-draf')->dailyAt('03:00');
Schedule::command('slide:bersih')->dailyAt('03:10');
Schedule::command('pinjaman:semak-lewat')->hourly()->withoutOverlapping();
Schedule::command('notifikasi:harian')->dailyAt('08:00')->timezone('Asia/Kuala_Lumpur')->withoutOverlapping();
