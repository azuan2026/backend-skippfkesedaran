<?php

namespace App\Services;

use App\Enums\BahanStatus;
use App\Models\Bahan;
use Illuminate\Support\Facades\Cache;

/**
 * Had jumlah storan (bucket fail + bucket backup), cth. kekal dalam had percuma R2 10 GB.
 *
 * Penggunaan = saiz sebenar objek dalam bucket (disenarai & dicache 10 minit; cache dibuang setiap kali
 * fail dimuat naik/dipadam) + saiz draf yang sedang dimuat naik (tempahan). `STORAN_KUOTA_GB=0` = tiada had.
 */
class KuotaStoran
{
    public const CACHE = 'storan.guna';

    public function __construct(private BahanStorage $storage) {}

    public function had(): int
    {
        return (int) round((float) config('bahan.kuota_gb') * 1024 ** 3);
    }

    /** Bait dalam bucket fail + bucket backup (jika ditetapkan). */
    public function guna(): int
    {
        return (int) Cache::remember(self::CACHE, 600, function () {
            $n = $this->storage->jumlahSaiz();
            $backup = config('bahan.backup_bucket');
            if ($backup && $backup !== $this->storage->bucket()) {
                $n += $this->storage->jumlahSaiz((string) $backup);
            }

            return $n;
        });
    }

    /** Draf yang sedang dimuat naik (belum dalam bucket sepenuhnya). */
    public function tempahan(): int
    {
        return (int) Bahan::query()->where('status', BahanStatus::Draf->value)->sum('saiz');
    }

    public function bolehMuat(int $saiz): bool
    {
        $had = $this->had();

        return $had <= 0 || $this->guna() + $this->tempahan() + $saiz <= $had;
    }

    /** Mesej ralat untuk pengguna, atau null jika muat. */
    public function semak(int $saiz): ?string
    {
        if ($this->bolehMuat($saiz)) {
            return null;
        }

        return sprintf(
            'Storan platform hampir penuh (%s daripada %s digunakan). Fail ini tidak dapat dimuat naik. Hubungi superadmin untuk kosongkan ruang.',
            self::gb($this->guna() + $this->tempahan()),
            self::gb($this->had()),
        );
    }

    public static function lupakan(): void
    {
        Cache::forget(self::CACHE);
    }

    /** @return array{guna: int, tempahan: int, had: int, peratus: float|null} */
    public function ringkasan(): array
    {
        $guna = $this->guna();
        $tempahan = $this->tempahan();
        $had = $this->had();

        return [
            'guna' => $guna,
            'tempahan' => $tempahan,
            'had' => $had,
            'peratus' => $had > 0 ? round(($guna + $tempahan) / $had * 100, 1) : null,
        ];
    }

    public static function gb(int $bait): string
    {
        return number_format($bait / 1024 ** 3, 2).' GB';
    }
}
