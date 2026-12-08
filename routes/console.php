<?php

use App\Enums\BahanStatus;
use App\Models\Bahan;
use App\Services\BahanStorage;
use Illuminate\Support\Facades\Artisan;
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

Artisan::command('bahan:sedia-bucket {--origin=* : Origin frontend dibenarkan (lalai FRONTEND_URL)}', function (BahanStorage $storage) {
    $origins = $this->option('origin') ?: [rtrim((string) config('app.frontend_url'), '/')];
    $created = $storage->ensureBucket(array_values(array_filter($origins)));
    $this->info(($created ? 'Bucket dicipta. ' : 'Bucket sedia ada. ').'CORS: '.implode(', ', $origins));
})->purpose('Cipta bucket fail bahan & tetapkan CORS');

Schedule::command('bahan:bersih-draf')->dailyAt('03:00');
