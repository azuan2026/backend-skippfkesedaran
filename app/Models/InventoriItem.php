<?php

namespace App\Models;

use App\Enums\JenisItem;
use App\Enums\Role;
use App\Enums\UnitStatus;
use App\Services\BahanStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Item inventori stor.
 *
 * @property string $id
 * @property string $cawangan_id
 * @property string $kod
 * @property string $nama
 * @property int $kategori_inventori_id
 * @property JenisItem $jenis
 * @property int $kuantiti
 * @property string|null $lokasi_simpanan
 * @property string|null $nilai
 * @property string|null $keterangan
 * @property string|null $gambar_key
 * @property string|null $thumbnail_key
 * @property string $dicipta_oleh
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property-read KategoriInventori|null $kategori
 * @property-read Collection<int, InventoriUnit> $units
 */
class InventoriItem extends Model
{
    use HasUlids, SoftDeletes;

    protected $table = 'inventori_item';

    protected $fillable = [
        'cawangan_id', 'kod', 'nama', 'kategori_inventori_id', 'jenis', 'kuantiti', 'lokasi_simpanan',
        'nilai', 'keterangan', 'gambar_key', 'thumbnail_key', 'dicipta_oleh',
    ];

    /** Kiraan unit ikut status (untuk senarai). */
    public const UNIT_COUNTS = ['dalam_stor', 'dipinjam', 'penyelenggaraan', 'hilang'];

    protected function casts(): array
    {
        return ['jenis' => JenisItem::class, 'kuantiti' => 'integer', 'nilai' => 'decimal:2'];
    }

    /** @return BelongsTo<KategoriInventori, $this> */
    public function kategori(): BelongsTo
    {
        return $this->belongsTo(KategoriInventori::class, 'kategori_inventori_id');
    }

    /** @return HasMany<InventoriUnit, $this> */
    public function units(): HasMany
    {
        return $this->hasMany(InventoriUnit::class, 'item_id')->orderBy('kod');
    }

    /** @return HasMany<InventoriPergerakan, $this> */
    public function pergerakan(): HasMany
    {
        return $this->hasMany(InventoriPergerakan::class, 'item_id')->latest('id');
    }

    public static function canManage(User $user): bool
    {
        return $user->hasRole(Role::PengurusStor, Role::Superadmin);
    }

    /**
     * Tambah kiraan unit ikut status pada query.
     *
     * @param  Builder<InventoriItem>  $query
     * @return Builder<InventoriItem>
     */
    public function scopeWithUnitCounts(Builder $query): Builder
    {
        $counts = [];
        foreach (self::UNIT_COUNTS as $status) {
            $counts["units as unit_{$status}"] = fn (Builder $q) => $q->where('status', $status);
        }

        return $query->withCount($counts);
    }

    /**
     * Kod item seterusnya untuk cawangan (cth. INV-0007). Mesti dipanggil dalam transaksi.
     */
    public static function nextKod(string $cawanganId): string
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["inventori_kod:{$cawanganId}"]);
        $prefix = (string) config('inventori.kod_prefix');
        $last = self::withTrashed()->where('cawangan_id', $cawanganId)
            ->where('kod', 'like', "{$prefix}-%")
            ->orderByRaw('length(kod) desc, kod desc')
            ->value('kod');
        $n = $last ? ((int) substr($last, strlen($prefix) + 1)) + 1 : 1;

        return sprintf('%s-%04d', $prefix, $n);
    }

    /**
     * Cipta N unit baharu (kod ITEM-01, ITEM-02, …) dan rekod pergerakan. Mesti dalam transaksi.
     *
     * @return list<InventoriUnit>
     */
    public function addUnits(int $count, ?string $userId, string $jenis = 'unit_tambah'): array
    {
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["inventori_unit:{$this->id}"]);
        $last = InventoriUnit::where('item_id', $this->id)->orderByRaw('length(kod) desc, kod desc')->value('kod');
        $n = $last ? (int) substr($last, strlen($this->kod) + 1) : 0;

        $units = [];
        for ($i = 0; $i < $count; $i++) {
            $n++;
            $units[] = InventoriUnit::create([
                'item_id' => $this->id,
                'kod' => sprintf('%s-%02d', $this->kod, $n),
                'status' => UnitStatus::DalamStor,
            ]);
        }
        if ($count > 0) {
            InventoriPergerakan::create([
                'item_id' => $this->id, 'jenis' => $jenis, 'kuantiti' => $count, 'user_id' => $userId,
            ]);
        }

        return $units;
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        if ($this->jenis === JenisItem::Pukal) {
            return ['jumlah' => $this->kuantiti, 'tersedia' => $this->kuantiti];
        }

        $counts = [];
        foreach (self::UNIT_COUNTS as $status) {
            $attr = "unit_{$status}";
            $counts[$status] = isset($this->attributes[$attr])
                ? (int) $this->attributes[$attr]
                : $this->units->where('status', UnitStatus::from($status))->count();
        }

        return [
            'jumlah' => array_sum($counts),
            'tersedia' => $counts['dalam_stor'],
            'dipinjam' => $counts['dipinjam'],
            'penyelenggaraan' => $counts['penyelenggaraan'],
            'hilang' => $counts['hilang'],
        ];
    }

    /**
     * Unit + pinjaman aktif (jika sedang dipinjam).
     *
     * @return list<array<string, mixed>>
     */
    private function unitsWithLoans(): array
    {
        $loans = PinjamanUnit::query()->with('baris.pinjaman:id,kod,pemohon_id,tarikh_pulang,status')
            ->whereIn('unit_id', $this->units->pluck('id'))->whereNull('pulang_pada')->get()
            ->mapWithKeys(fn (PinjamanUnit $pu) => [$pu->unit_id => [
                'id' => $pu->baris->pinjaman->id,
                'kod' => $pu->baris->pinjaman->kod,
                'tarikhPulang' => $pu->baris->pinjaman->tarikh_pulang->toDateString(),
                'status' => $pu->baris->pinjaman->status->value,
            ]]);

        return $this->units->map(fn (InventoriUnit $u) => $u->toApi() + ['pinjaman' => $loans[$u->id] ?? null])->values()->all();
    }

    /** @return array<string, mixed> */
    public function toApi(User $viewer, bool $detail = false): array
    {
        $storage = app(BahanStorage::class);
        $manage = self::canManage($viewer);

        $out = [
            'id' => $this->id,
            'kod' => $this->kod,
            'nama' => $this->nama,
            'kategori' => $this->kategori?->brief(),
            'jenis' => $this->jenis->value,
            'lokasiSimpanan' => $this->lokasi_simpanan,
            'ringkasan' => $this->summary(),
            'thumbnailUrl' => $this->thumbnail_key ? $storage->presignGet($this->thumbnail_key) : null,
        ];

        if (! $detail) {
            return $out;
        }

        return $out + [
            'kuantiti' => $this->kuantiti,
            'nilai' => $this->nilai,
            'keterangan' => $this->keterangan,
            'gambarUrl' => $this->gambar_key ? $storage->presignGet($this->gambar_key) : null,
            'units' => $this->jenis === JenisItem::Berunit ? $this->unitsWithLoans() : [],
            'createdAt' => $this->created_at->toIso8601String(),
            'kebenaran' => ['urus' => $manage],
        ];
    }
}
