<?php

namespace App\Jobs;

use App\Models\Bahan;
use App\Services\BahanStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\ImageManager;
use Throwable;

/**
 * Jana thumbnail (gambar/poster) atau poster frame + preview (video) untuk satu bahan.
 * Berjalan dalam worker media (queue "media"), bukan dalam request.
 */
class ProsesMediaBahan implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 2;

    private const THUMB_MAX = 800;

    public function __construct(public string $bahanId)
    {
        $this->onQueue('media');
    }

    public function handle(BahanStorage $storage): void
    {
        $bahan = Bahan::withTrashed()->find($this->bahanId);
        if (! $bahan || $bahan->upload_id) {
            return;
        }

        $dir = sys_get_temp_dir().'/bahan-'.$bahan->id;
        @mkdir($dir, 0700, true);
        try {
            $base = dirname($bahan->storage_key);
            if (str_starts_with($bahan->mime, 'video/')) {
                $this->video($bahan, $storage, $dir, $base);
            } else {
                $this->image($bahan, $storage, $dir, $base);
            }
            $bahan->media_status = 'siap';
            $bahan->save();
        } finally {
            foreach (glob("{$dir}/*") ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function failed(?Throwable $e): void
    {
        Log::warning('Proses media bahan gagal', ['bahan' => $this->bahanId, 'ralat' => $e?->getMessage()]);
        Bahan::withTrashed()->whereKey($this->bahanId)->update(['media_status' => 'gagal']);
    }

    private function image(Bahan $bahan, BahanStorage $storage, string $dir, string $base): void
    {
        $src = "{$dir}/asal";
        $storage->download($bahan->storage_key, $src);
        $thumb = "{$dir}/thumb.jpg";

        if (in_array($bahan->mime, ['image/heic', 'image/heif'], true)) {
            // GD tak sokong HEIC: cuba FFmpeg (versi baharu boleh baca HEIF).
            $this->ffmpeg(['-i', $src, '-frames:v', '1', '-vf', $this->scaleFilter(), '-q:v', '4', $thumb]);
            [$w, $h] = getimagesize($thumb) ?: [null, null];
        } else {
            $manager = new ImageManager(new Driver);
            $img = $manager->decodePath($src); // orientasi EXIF dibetulkan secara automatik
            $w = $img->width();
            $h = $img->height();
            $img->scaleDown(self::THUMB_MAX, self::THUMB_MAX)->encode(new JpegEncoder(quality: 80))->save($thumb);
        }

        $key = "{$base}/thumb.jpg";
        $storage->upload($thumb, $key, 'image/jpeg');
        $bahan->fill(['thumbnail_key' => $key, 'lebar' => $w, 'tinggi' => $h]);
    }

    private function video(Bahan $bahan, BahanStorage $storage, string $dir, string $base): void
    {
        // FFmpeg baca terus dari storage (HTTP range): tak perlu muat turun video penuh.
        $url = $storage->internalUrl($bahan->storage_key);
        $probe = $this->probe($url);
        $duration = (float) ($probe['format']['duration'] ?? 0);
        $stream = [];
        foreach ((array) ($probe['streams'] ?? []) as $st) {
            if (is_array($st) && ($st['codec_type'] ?? null) === 'video') {
                $stream = $st;
                break;
            }
        }
        [$w, $h] = $this->displaySize($stream);

        $poster = "{$dir}/poster.jpg";
        $at = $duration > 2 ? min(1.0, $duration / 2) : 0;
        $this->ffmpeg(['-ss', (string) $at, '-i', $url, '-frames:v', '1', '-vf', $this->scaleFilter(), '-q:v', '4', $poster]);
        $storage->upload($poster, "{$base}/poster.jpg", 'image/jpeg');
        $bahan->fill(['thumbnail_key' => "{$base}/poster.jpg", 'lebar' => $w, 'tinggi' => $h, 'durasi' => $duration ?: null]);

        if ($this->needsPreview($bahan, $stream, $h)) {
            $preview = "{$dir}/preview.mp4";
            $this->ffmpeg([
                '-i', $url, '-map', '0:v:0', '-map', '0:a:0?',
                '-vf', "scale=-2:'min(720,ih)'", '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '28',
                '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '96k', '-movflags', '+faststart', $preview,
            ]);
            $storage->upload($preview, "{$base}/preview.mp4", 'video/mp4');
            $bahan->preview_key = "{$base}/preview.mp4";
        }
    }

    /**
     * Preview diperlukan bila video asal tak sesuai distrim terus di pelayar.
     *
     * @param  array<string, mixed>  $stream
     */
    private function needsPreview(Bahan $bahan, array $stream, ?int $h): bool
    {
        if (! config('bahan.video_preview')) {
            return false;
        }
        $h264 = ($stream['codec_name'] ?? '') === 'h264';

        return ! $h264
            || $bahan->mime !== 'video/mp4'
            || ($h ?? 0) > 720
            || $bahan->saiz > (int) config('bahan.preview_jika_melebihi');
    }

    /**
     * Saiz paparan (ambil kira putaran video telefon).
     *
     * @param  array<string, mixed>  $stream
     * @return array{0: int|null, 1: int|null}
     */
    private function displaySize(array $stream): array
    {
        $w = isset($stream['width']) ? (int) $stream['width'] : null;
        $h = isset($stream['height']) ? (int) $stream['height'] : null;
        $rotation = (int) ($stream['tags']['rotate'] ?? 0);
        foreach ($stream['side_data_list'] ?? [] as $sd) {
            if (isset($sd['rotation'])) {
                $rotation = (int) $sd['rotation'];
            }
        }

        return abs($rotation) % 180 === 90 ? [$h, $w] : [$w, $h];
    }

    private function scaleFilter(): string
    {
        $m = self::THUMB_MAX;

        return "scale='min({$m},iw)':'min({$m},ih)':force_original_aspect_ratio=decrease";
    }

    /** @return array<string, mixed> */
    private function probe(string $url): array
    {
        $res = Process::timeout(120)->run([
            'ffprobe', '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $url,
        ]);
        if (! $res->successful()) {
            throw new \RuntimeException('ffprobe gagal: '.mb_substr($res->errorOutput(), 0, 500));
        }

        return (array) json_decode($res->output(), true);
    }

    /** @param list<string> $args */
    private function ffmpeg(array $args): void
    {
        $res = Process::timeout($this->timeout - 60)->run(['ffmpeg', '-hide_banner', '-loglevel', 'error', '-y', ...$args]);
        if (! $res->successful()) {
            throw new \RuntimeException('ffmpeg gagal: '.mb_substr($res->errorOutput(), 0, 500));
        }
    }
}
