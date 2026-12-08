<?php

namespace App\Enums;

enum JenisBahan: string
{
    case Poster = 'poster';
    case Gambar = 'gambar';
    case Video = 'video';
    case Dokumen = 'dokumen';

    public function maxBytes(): int
    {
        return (int) config("bahan.had_saiz.{$this->value}");
    }

    /** @return array<string, string> MIME → sambungan */
    public function mimes(): array
    {
        return (array) config("bahan.mime.{$this->value}");
    }

    public function extensionFor(string $mime): ?string
    {
        return $this->mimes()[$mime] ?? null;
    }
}
