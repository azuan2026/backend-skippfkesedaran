<?php

namespace Tests\Fakes;

use App\Services\BahanStorage;

/** Object storage dalam memori untuk ujian (tiada S3 dalam CI). */
class FakeBahanStorage extends BahanStorage
{
    /** @var array<string, string> key → kandungan */
    public array $objects = [];

    /** @var array<string, array{key: string, parts: array<int, string>}> */
    public array $uploads = [];

    public function bucket(): string
    {
        return 'ujian';
    }

    public function createMultipart(string $key, string $mime): string
    {
        $id = 'up-'.count($this->uploads).'-'.bin2hex(random_bytes(4));
        $this->uploads[$id] = ['key' => $key, 'parts' => []];

        return $id;
    }

    public function presignPut(string $key, string $mime): string
    {
        return "https://storage.test/{$key}?put&X-Amz-Signature=x";
    }

    public function presignParts(string $key, string $uploadId, array $parts): array
    {
        return array_map(fn ($n) => ['bahagian' => $n, 'url' => "https://storage.test/{$key}?partNumber={$n}&uploadId={$uploadId}"], $parts);
    }

    public function listParts(string $key, string $uploadId): array
    {
        $out = [];
        foreach ($this->uploads[$uploadId]['parts'] ?? [] as $n => $data) {
            $out[] = ['bahagian' => $n, 'etag' => md5($data), 'saiz' => strlen($data)];
        }

        return $out;
    }

    public function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        $data = $this->uploads[$uploadId]['parts'];
        ksort($data);
        $this->objects[$key] = implode('', $data);
        unset($this->uploads[$uploadId]);
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        unset($this->uploads[$uploadId]);
    }

    public function size(string $key): ?int
    {
        return isset($this->objects[$key]) ? strlen($this->objects[$key]) : null;
    }

    public function head(string $key, int $bytes = 4100): string
    {
        return substr($this->objects[$key] ?? '', 0, $bytes);
    }

    public function presignGet(string $key, ?string $downloadName = null, ?string $contentType = null): string
    {
        return "https://storage.test/{$key}?X-Amz-Signature=x".($downloadName ? '&dl='.rawurlencode($downloadName) : '');
    }

    /** FFmpeg dalam ujian membaca dari fail sementara. */
    public function internalUrl(string $key): string
    {
        $path = sys_get_temp_dir().'/fake-'.md5($key);
        file_put_contents($path, $this->objects[$key] ?? '');

        return $path;
    }

    public function readStream(string $key)
    {
        $h = fopen('php://memory', 'r+');
        fwrite($h, $this->objects[$key] ?? '');
        rewind($h);

        return $h;
    }

    public function download(string $key, string $path): void
    {
        file_put_contents($path, $this->objects[$key] ?? '');
    }

    public function upload(string $path, string $key, string $mime): void
    {
        $this->objects[$key] = (string) file_get_contents($path);
    }

    public function delete(array $keys): void
    {
        foreach (array_filter($keys) as $k) {
            unset($this->objects[$k]);
        }
    }

    /** @var array<string, int> saiz bucket lain (cth. backup) */
    public array $saizBucketLain = [];

    public function jumlahSaiz(?string $bucket = null): int
    {
        if ($bucket !== null && $bucket !== $this->bucket()) {
            return $this->saizBucketLain[$bucket] ?? 0;
        }

        return array_sum(array_map('strlen', $this->objects));
    }

    // ── Bantuan ujian: simulasi pelayar memuat naik ─────────────────────────────

    public function put(string $key, string $data): void
    {
        $this->objects[$key] = $data;
    }

    public function putPart(string $uploadId, int $n, string $data): void
    {
        $this->uploads[$uploadId]['parts'][$n] = $data;
    }
}
