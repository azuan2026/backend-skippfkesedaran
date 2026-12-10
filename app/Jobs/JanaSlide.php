<?php

namespace App\Jobs;

use App\Models\SlideJob;
use App\Notifications\Notifikasi;
use App\Notifications\SlideSiap;
use App\Services\BahanStorage;
use App\Services\KuotaStoran;
use App\Services\PenjanaSlide;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Jana slide .pptx di latar belakang (queue media). */
class JanaSlide implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public string $jobId)
    {
        $this->onQueue('media');
    }

    public function handle(PenjanaSlide $penjana, BahanStorage $storage): void
    {
        $job = SlideJob::find($this->jobId);
        if (! $job || $job->status !== 'menunggu') {
            return;
        }
        $job->update(['status' => 'diproses']);
        $mula = hrtime(true);
        $dir = sys_get_temp_dir().'/slide-'.$job->id;
        File::ensureDirectoryExists($dir);

        try {
            ['path' => $path, 'slides' => $slides] = $penjana->jana($job, $dir);
            if (! app(KuotaStoran::class)->bolehMuat((int) filesize($path))) {
                $job->update(['status' => 'gagal', 'ralat' => 'Storan platform penuh: slide tidak dapat disimpan. Hubungi superadmin untuk kosongkan ruang.', 'selesai_pada' => now()]);

                return;
            }
            $key = "slide/{$job->id}.pptx";
            $storage->upload($path, $key, 'application/vnd.openxmlformats-officedocument.presentationml.presentation');
            $job->update([
                'status' => 'siap', 'output_key' => $key, 'saiz' => filesize($path) ?: null, 'bilangan_slide' => $slides,
                'tempoh_ms' => (int) ((hrtime(true) - $mula) / 1e6), 'selesai_pada' => now(),
            ]);
            $job->loadMissing('user');
            Notifikasi::kepada([$job->user], new SlideSiap($job));
        } catch (Throwable $e) {
            Log::error('Jana slide gagal', ['job' => $job->id, 'error' => $e->getMessage()]);
            $job->update(['status' => 'gagal', 'ralat' => 'Slide gagal dijana. Cuba semula atau kurangkan bilangan gambar/video.', 'selesai_pada' => now()]);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
