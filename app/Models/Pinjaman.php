<?php

namespace App\Models;

use App\Enums\PinjamanStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Permohonan pinjaman barang stor.
 *
 * @property string $id
 * @property string $cawangan_id
 * @property string $kod
 * @property string $pemohon_id
 * @property string|null $event_id
 * @property string|null $tujuan
 * @property Carbon $tarikh_ambil
 * @property Carbon $tarikh_pulang
 * @property PinjamanStatus $status
 * @property string|null $sebab
 * @property string|null $catatan
 * @property string|null $disemak_oleh
 * @property Carbon|null $disemak_pada
 * @property string|null $dikeluarkan_oleh
 * @property Carbon|null $dikeluarkan_pada
 * @property Carbon|null $dipulangkan_pada
 * @property Carbon|null $lewat_pada
 * @property Carbon $created_at
 * @property-read User $pemohon
 * @property-read Event|null $event
 * @property-read User|null $penyemak
 * @property-read User|null $pengeluar
 * @property-read Collection<int, PinjamanItem> $baris
 */
class Pinjaman extends Model
{
    use HasUlids;

    protected $table = 'pinjaman';

    public const WITH_LIST = ['pemohon', 'event', 'baris.item', 'baris.units.unit'];

    public const WITH_DETAIL = [...self::WITH_LIST, 'penyemak', 'pengeluar'];

    protected $fillable = [
        'cawangan_id', 'kod', 'pemohon_id', 'event_id', 'tujuan', 'tarikh_ambil', 'tarikh_pulang', 'status',
        'sebab', 'catatan', 'disemak_oleh', 'disemak_pada', 'dikeluarkan_oleh', 'dikeluarkan_pada',
        'dipulangkan_pada', 'lewat_pada',
    ];

    protected function casts(): array
    {
        return [
            'tarikh_ambil' => 'date',
            'tarikh_pulang' => 'date',
            'status' => PinjamanStatus::class,
            'disemak_pada' => 'datetime',
            'dikeluarkan_pada' => 'datetime',
            'dipulangkan_pada' => 'datetime',
            'lewat_pada' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function pemohon(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pemohon_id');
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<User, $this> */
    public function penyemak(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disemak_oleh');
    }

    /** @return BelongsTo<User, $this> */
    public function pengeluar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dikeluarkan_oleh');
    }

    /** @return HasMany<PinjamanItem, $this> */
    public function baris(): HasMany
    {
        return $this->hasMany(PinjamanItem::class)->orderBy('id');
    }

    // ── Kebenaran ───────────────────────────────────────────────────────────

    public static function isApprover(User $user): bool
    {
        return Event::isApprover($user);
    }

    public static function isStor(User $user): bool
    {
        return InventoriItem::canManage($user);
    }

    /** Penyelaras & Pengurus Stor nampak semua pinjaman cawangan. */
    public static function seesAll(User $user): bool
    {
        return self::isApprover($user) || self::isStor($user);
    }

    public function canView(User $user): bool
    {
        return $this->pemohon_id === $user->id || self::seesAll($user);
    }

    public function canEdit(User $user): bool
    {
        return $this->pemohon_id === $user->id
            && in_array($this->status, [PinjamanStatus::Dimohon, PinjamanStatus::Ditolak], true);
    }

    public function canReview(User $user): bool
    {
        return self::isApprover($user) && $this->status === PinjamanStatus::Dimohon;
    }

    public function canCancel(User $user): bool
    {
        return ($this->pemohon_id === $user->id || self::isApprover($user))
            && in_array($this->status, [PinjamanStatus::Dimohon, PinjamanStatus::Diluluskan], true);
    }

    public function canIssue(User $user): bool
    {
        return self::isStor($user) && $this->status === PinjamanStatus::Diluluskan;
    }

    public function canReturn(User $user): bool
    {
        return self::isStor($user) && in_array($this->status, PinjamanStatus::out(), true);
    }

    /**
     * @param  Builder<Pinjaman>  $query
     * @return Builder<Pinjaman>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $query->where('cawangan_id', Event::cawanganOf($user));

        return self::seesAll($user) ? $query : $query->where('pemohon_id', $user->id);
    }

    /** Kod seterusnya, cth. PJ-2026-0007. Mesti dalam transaksi. */
    public static function nextKod(string $cawanganId): string
    {
        $year = now('Asia/Kuala_Lumpur')->year;
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ["pinjaman_kod:{$cawanganId}:{$year}"]);
        $prefix = "PJ-{$year}-";
        $last = self::query()->where('cawangan_id', $cawanganId)->where('kod', 'like', "{$prefix}%")
            ->orderByRaw('length(kod) desc, kod desc')->value('kod');
        $n = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return sprintf('%s%04d', $prefix, $n);
    }

    /** Semua barang sudah dipulangkan? */
    public function allReturned(): bool
    {
        return $this->baris->every(fn (PinjamanItem $b) => ! $b->outstanding());
    }

    public function isOverdue(): bool
    {
        return in_array($this->status, PinjamanStatus::out(), true)
            && $this->tarikh_pulang->lt(now('Asia/Kuala_Lumpur')->startOfDay());
    }

    /** @return array<string, mixed> */
    public function toApi(User $viewer, bool $detail = false): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;

        $out = [
            'id' => $this->id,
            'kod' => $this->kod,
            'status' => $this->status->value,
            'pemohon' => $person($this->pemohon),
            'event' => $this->event ? ['id' => $this->event->id, 'nama' => $this->event->nama] : null,
            'tujuan' => $this->tujuan,
            'tarikhAmbil' => $this->tarikh_ambil->toDateString(),
            'tarikhPulang' => $this->tarikh_pulang->toDateString(),
            'ringkasanItem' => $this->baris->map(fn (PinjamanItem $b) => [
                'nama' => $b->item->nama, 'kuantiti' => $b->kuantiti,
            ])->values()->all(),
            'createdAt' => $this->created_at->toIso8601String(),
        ];

        if (! $detail) {
            return $out;
        }

        return $out + [
            'sebab' => $this->sebab,
            'catatan' => $this->catatan,
            'baris' => $this->baris->map->toApi()->values()->all(),
            'penyemak' => $person($this->penyemak),
            'disemakPada' => $this->disemak_pada?->toIso8601String(),
            'pengeluar' => $person($this->pengeluar),
            'dikeluarkanPada' => $this->dikeluarkan_pada?->toIso8601String(),
            'dipulangkanPada' => $this->dipulangkan_pada?->toIso8601String(),
            'kebenaran' => [
                'edit' => $this->canEdit($viewer),
                'semak' => $this->canReview($viewer),
                'batal' => $this->canCancel($viewer),
                'keluar' => $this->canIssue($viewer),
                'pulang' => $this->canReturn($viewer),
            ],
        ];
    }
}
