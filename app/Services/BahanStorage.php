<?php

namespace App\Services;

use Aws\CommandInterface;
use Aws\S3\S3Client;
use Illuminate\Support\Str;

/**
 * Akses object storage (S3-compatible: R2 / MinIO) untuk fail bahan.
 *
 * Dua klien: `server` (operasi dari backend/worker) dan `public` (menandatangani URL yang dibuka pelayar,
 * kerana host dalam tandatangan mesti sama dengan host yang pelayar panggil).
 */
class BahanStorage
{
    private ?S3Client $server = null;

    private ?S3Client $public = null;

    public function bucket(): string
    {
        return (string) $this->diskConfig()['bucket'];
    }

    public function partSize(): int
    {
        return (int) config('bahan.saiz_bahagian');
    }

    /** Fail lebih besar dari satu bahagian dimuat naik secara multipart (boleh disambung). */
    public function isMultipart(int $size): bool
    {
        return $size > $this->partSize();
    }

    public function partCount(int $size): int
    {
        return max(1, (int) ceil($size / $this->partSize()));
    }

    public function createMultipart(string $key, string $mime): string
    {
        $res = $this->server()->createMultipartUpload([
            'Bucket' => $this->bucket(), 'Key' => $key, 'ContentType' => $mime,
        ]);

        return (string) $res['UploadId'];
    }

    /** URL PUT untuk muat naik sekali gus. */
    public function presignPut(string $key, string $mime): string
    {
        $cmd = $this->publicClient()->getCommand('PutObject', [
            'Bucket' => $this->bucket(), 'Key' => $key, 'ContentType' => $mime,
        ]);

        return $this->sign($cmd, (int) config('bahan.tempoh_url_upload'));
    }

    /**
     * @param  list<int>  $parts
     * @return list<array{bahagian: int, url: string}>
     */
    public function presignParts(string $key, string $uploadId, array $parts): array
    {
        $out = [];
        foreach ($parts as $n) {
            $cmd = $this->publicClient()->getCommand('UploadPart', [
                'Bucket' => $this->bucket(), 'Key' => $key, 'UploadId' => $uploadId, 'PartNumber' => $n,
            ]);
            $out[] = ['bahagian' => $n, 'url' => $this->sign($cmd, (int) config('bahan.tempoh_url_upload'))];
        }

        return $out;
    }

    /**
     * Bahagian yang sudah dimuat naik (untuk sambung semula & lengkapkan).
     *
     * @return list<array{bahagian: int, etag: string, saiz: int}>
     */
    public function listParts(string $key, string $uploadId): array
    {
        $out = [];
        $marker = 0;
        do {
            $res = $this->server()->listParts([
                'Bucket' => $this->bucket(), 'Key' => $key, 'UploadId' => $uploadId, 'PartNumberMarker' => $marker,
            ]);
            foreach ($res['Parts'] ?? [] as $p) {
                $out[] = ['bahagian' => (int) $p['PartNumber'], 'etag' => (string) $p['ETag'], 'saiz' => (int) $p['Size']];
            }
            $marker = (int) ($res['NextPartNumberMarker'] ?? 0);
        } while (! empty($res['IsTruncated']));

        return $out;
    }

    /** @param list<array{bahagian: int, etag: string, saiz: int}> $parts */
    public function completeMultipart(string $key, string $uploadId, array $parts): void
    {
        usort($parts, fn ($a, $b) => $a['bahagian'] <=> $b['bahagian']);
        $this->server()->completeMultipartUpload([
            'Bucket' => $this->bucket(), 'Key' => $key, 'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => array_map(
                fn ($p) => ['PartNumber' => $p['bahagian'], 'ETag' => $p['etag']],
                $parts,
            )],
        ]);
        KuotaStoran::lupakan();
    }

    public function abortMultipart(string $key, string $uploadId): void
    {
        try {
            $this->server()->abortMultipartUpload(['Bucket' => $this->bucket(), 'Key' => $key, 'UploadId' => $uploadId]);
        } catch (\Throwable) {
            // sudah tiada / tamat: abaikan
        }
    }

    /** Saiz objek, atau null jika tiada. */
    public function size(string $key): ?int
    {
        try {
            return (int) $this->server()->headObject(['Bucket' => $this->bucket(), 'Key' => $key])['ContentLength'];
        } catch (\Throwable) {
            return null;
        }
    }

    /** Beberapa bait pertama fail (untuk kenal pasti jenis fail sebenar). */
    public function head(string $key, int $bytes = 4100): string
    {
        $res = $this->server()->getObject([
            'Bucket' => $this->bucket(), 'Key' => $key, 'Range' => 'bytes=0-'.($bytes - 1),
        ]);

        return (string) $res['Body'];
    }

    /** URL GET bertempoh untuk pelayar. `$downloadName` → muat turun sebagai lampiran. */
    public function presignGet(string $key, ?string $downloadName = null, ?string $contentType = null): string
    {
        $args = ['Bucket' => $this->bucket(), 'Key' => $key];
        if ($downloadName !== null) {
            $ascii = Str::ascii($downloadName);
            $args['ResponseContentDisposition'] = sprintf(
                'attachment; filename="%s"; filename*=UTF-8\'\'%s',
                str_replace(['"', '\\'], '', $ascii),
                rawurlencode($downloadName),
            );
        }
        if ($contentType !== null) {
            $args['ResponseContentType'] = $contentType;
        }

        return $this->sign($this->publicClient()->getCommand('GetObject', $args), (int) config('bahan.tempoh_url_lihat'));
    }

    /** URL GET untuk FFmpeg dalam worker (host dalaman). */
    public function internalUrl(string $key): string
    {
        return $this->sign($this->server()->getCommand('GetObject', ['Bucket' => $this->bucket(), 'Key' => $key]), 120);
    }

    /** @return resource */
    public function readStream(string $key)
    {
        $res = $this->server()->getObject(['Bucket' => $this->bucket(), 'Key' => $key]);

        return $res['Body']->detach();
    }

    public function download(string $key, string $path): void
    {
        $this->server()->getObject(['Bucket' => $this->bucket(), 'Key' => $key, 'SaveAs' => $path]);
    }

    public function upload(string $path, string $key, string $mime): void
    {
        $this->server()->putObject([
            'Bucket' => $this->bucket(), 'Key' => $key, 'SourceFile' => $path, 'ContentType' => $mime,
        ]);
        KuotaStoran::lupakan();
    }

    /** Jumlah saiz semua objek dalam bucket (lalai: bucket fail). */
    public function jumlahSaiz(?string $bucket = null): int
    {
        $n = 0;
        foreach ($this->server()->getPaginator('ListObjectsV2', ['Bucket' => $bucket ?? $this->bucket()]) as $page) {
            foreach ($page['Contents'] ?? [] as $o) {
                $n += (int) $o['Size'];
            }
        }

        return $n;
    }

    /** @param list<string|null> $keys */
    public function delete(array $keys): void
    {
        $keys = array_values(array_filter($keys));
        if ($keys === []) {
            return;
        }
        $this->server()->deleteObjects([
            'Bucket' => $this->bucket(),
            'Delete' => ['Objects' => array_map(fn ($k) => ['Key' => $k], $keys), 'Quiet' => true],
        ]);
        KuotaStoran::lupakan();
    }

    /**
     * Cipta bucket jika tiada dan tetapkan CORS (upload/muat turun terus dari pelayar).
     *
     * @param  list<string>  $origins
     */
    public function ensureBucket(array $origins): bool
    {
        $client = $this->server();
        $created = false;
        if (! $client->doesBucketExistV2($this->bucket())) {
            $client->createBucket(['Bucket' => $this->bucket()]);
            $created = true;
        }
        $client->putBucketCors(['Bucket' => $this->bucket(), 'CORSConfiguration' => ['CORSRules' => [[
            'AllowedOrigins' => $origins,
            'AllowedMethods' => ['GET', 'PUT', 'HEAD'],
            'AllowedHeaders' => ['*'],
            'ExposeHeaders' => ['ETag', 'Content-Length', 'Content-Range'],
            'MaxAgeSeconds' => 3600,
        ]]]]);

        return $created;
    }

    private function sign(CommandInterface $cmd, int $minutes): string
    {
        return (string) $this->publicClient()->createPresignedRequest($cmd, "+{$minutes} minutes")->getUri();
    }

    private function server(): S3Client
    {
        return $this->server ??= $this->makeClient($this->diskConfig()['endpoint'] ?? null);
    }

    private function publicClient(): S3Client
    {
        $endpoint = config('bahan.public_endpoint') ?: ($this->diskConfig()['endpoint'] ?? null);

        return $this->public ??= $this->makeClient($endpoint);
    }

    private function makeClient(?string $endpoint): S3Client
    {
        $c = $this->diskConfig();

        return new S3Client(array_filter([
            'version' => 'latest',
            'region' => $c['region'] ?: 'auto',
            'endpoint' => $endpoint ?: null,
            'use_path_style_endpoint' => (bool) ($c['use_path_style_endpoint'] ?? false),
            'credentials' => ['key' => (string) $c['key'], 'secret' => (string) $c['secret']],
            // R2 belum sokong checksum CRC lalai SDK baharu untuk presigned URL
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
        ], fn ($v) => $v !== null));
    }

    /** @return array<string, mixed> */
    private function diskConfig(): array
    {
        return (array) config('filesystems.disks.'.config('bahan.disk'));
    }
}
