<?php

namespace App\Models;

use App\Enums\EventStatus;
use App\Enums\Role;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $cawangan_id
 * @property string $nama
 * @property int $jenis_event_id
 * @property Carbon $mula
 * @property Carbon $tamat
 * @property int $daerah_id
 * @property int|null $lokasi_id
 * @property string|null $tempat
 * @property string|null $penganjur
 * @property int|null $sasaran_peserta
 * @property string|null $barang_diperlukan
 * @property string|null $catatan
 * @property EventStatus $status
 * @property string|null $sebab
 * @property string $pic_id
 * @property string $dicipta_oleh
 * @property string|null $disemak_oleh
 * @property Carbon|null $disemak_pada
 * @property Carbon $created_at
 */
class Event extends Model
{
    use HasUlids;

    /** Relasi untuk paparan senarai / butiran. */
    public const WITH_LIST = ['jenisEvent', 'daerah', 'lokasi', 'pic'];

    public const WITH_DETAIL = [...self::WITH_LIST, 'pegawai', 'pencipta', 'penyemak', 'laporan.penghantar'];

    protected $fillable = [
        'cawangan_id', 'nama', 'jenis_event_id', 'mula', 'tamat', 'daerah_id', 'lokasi_id', 'tempat',
        'penganjur', 'sasaran_peserta', 'barang_diperlukan', 'catatan', 'status', 'sebab', 'pic_id',
        'dicipta_oleh', 'disemak_oleh', 'disemak_pada',
    ];

    protected function casts(): array
    {
        return [
            'mula' => 'datetime',
            'tamat' => 'datetime',
            'disemak_pada' => 'datetime',
            'status' => EventStatus::class,
            'sasaran_peserta' => 'integer',
        ];
    }

    /** @return BelongsTo<JenisEvent, $this> */
    public function jenisEvent(): BelongsTo
    {
        return $this->belongsTo(JenisEvent::class);
    }

    /** @return BelongsTo<Daerah, $this> */
    public function daerah(): BelongsTo
    {
        return $this->belongsTo(Daerah::class);
    }

    /** @return BelongsTo<Lokasi, $this> */
    public function lokasi(): BelongsTo
    {
        return $this->belongsTo(Lokasi::class);
    }

    /** @return BelongsTo<User, $this> */
    public function pic(): BelongsTo
    {
        return $this->belongsTo(User::class, 'pic_id');
    }

    /** @return BelongsTo<User, $this> */
    public function pencipta(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dicipta_oleh');
    }

    /** @return BelongsTo<User, $this> */
    public function penyemak(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disemak_oleh');
    }

    /** @return BelongsToMany<User, $this> */
    public function pegawai(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'event_pegawai');
    }

    /** @return HasMany<Bahan, $this> */
    public function bahan(): HasMany
    {
        return $this->hasMany(Bahan::class);
    }

    /** @return HasOne<EventLaporan, $this> */
    public function laporan(): HasOne
    {
        return $this->hasOne(EventLaporan::class);
    }

    public static function isApprover(User $user): bool
    {
        return $user->hasRole(Role::Penyelaras, Role::Superadmin);
    }

    /** Pegawai yang terlibat: pencipta, PIC atau pegawai bertugas. */
    public function involves(User $user): bool
    {
        return in_array($user->id, [$this->dicipta_oleh, $this->pic_id], true)
            || $this->pegawai->contains('id', $user->id);
    }

    public function canView(User $user): bool
    {
        return in_array($this->status, EventStatus::public(), true) || self::isApprover($user) || $this->involves($user);
    }

    public function canEdit(User $user): bool
    {
        if (self::isApprover($user)) {
            return in_array($this->status, [EventStatus::Cadangan, EventStatus::Ditolak, EventStatus::Diluluskan], true);
        }

        return $this->dicipta_oleh === $user->id && in_array($this->status, [EventStatus::Cadangan, EventStatus::Ditolak], true);
    }

    public function canReview(User $user): bool
    {
        return self::isApprover($user) && $this->status === EventStatus::Cadangan;
    }

    public function canCancel(User $user): bool
    {
        if (self::isApprover($user)) {
            return in_array($this->status, [EventStatus::Cadangan, EventStatus::Diluluskan], true);
        }

        return $this->dicipta_oleh === $user->id && $this->status === EventStatus::Cadangan;
    }

    public function canReport(User $user): bool
    {
        return $this->status === EventStatus::Diluluskan
            && $this->tamat->lte(now())
            && ($this->pic_id === $user->id || self::isApprover($user));
    }

    /**
     * Event yang boleh dilihat pengguna dalam cawangannya.
     *
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $query->where('cawangan_id', self::cawanganOf($user));
        if (self::isApprover($user)) {
            return $query;
        }

        return $query->where(fn (Builder $w) => $w
            ->whereIn('status', array_map(fn ($s) => $s->value, EventStatus::public()))
            ->orWhere('dicipta_oleh', $user->id)
            ->orWhere('pic_id', $user->id)
            ->orWhereHas('pegawai', fn (Builder $p) => $p->where('users.id', $user->id)));
    }

    /**
     * @param  Builder<Event>  $query
     * @return Builder<Event>
     */
    public function scopeInvolving(Builder $query, string $userId): Builder
    {
        return $query->where(fn (Builder $w) => $w
            ->where('pic_id', $userId)
            ->orWhere('dicipta_oleh', $userId)
            ->orWhereHas('pegawai', fn (Builder $p) => $p->where('users.id', $userId)));
    }

    public static function cawanganOf(User $user): string
    {
        return $user->cawangan_id ?? (string) config('auth.default_cawangan_id');
    }

    /**
     * Event lain (Cadangan/Diluluskan) yang bertindih masa dengan mana-mana pegawai ini.
     *
     * @param  list<string>  $userIds
     * @return list<array<string, mixed>>
     */
    public static function conflicts(string $cawanganId, array $userIds, Carbon $mula, Carbon $tamat, ?string $exceptId = null): array
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if ($userIds === []) {
            return [];
        }

        $events = self::query()
            ->with(['pegawai:id,name', 'pic:id,name'])
            ->where('cawangan_id', $cawanganId)
            ->whereIn('status', array_map(fn ($s) => $s->value, EventStatus::scheduled()))
            ->when($exceptId, fn ($q, $id) => $q->whereKeyNot($id))
            ->where('mula', '<', $tamat)
            ->where('tamat', '>', $mula)
            ->where(fn (Builder $w) => $w
                ->whereIn('pic_id', $userIds)
                ->orWhereHas('pegawai', fn (Builder $p) => $p->whereIn('users.id', $userIds)))
            ->orderBy('mula')
            ->get();

        $out = [];
        foreach ($events as $e) {
            $people = collect([$e->pic])->merge($e->pegawai)->filter()->unique('id')
                ->filter(fn (User $u) => in_array($u->id, $userIds, true));
            foreach ($people as $u) {
                $out[] = [
                    'pegawai' => ['id' => $u->id, 'name' => $u->name],
                    'event' => [
                        'id' => $e->id,
                        'nama' => $e->nama,
                        'mula' => $e->mula->toIso8601String(),
                        'tamat' => $e->tamat->toIso8601String(),
                        'status' => $e->status->value,
                    ],
                ];
            }
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function toApi(User $viewer, bool $detail = false): array
    {
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;

        $out = [
            'id' => $this->id,
            'nama' => $this->nama,
            'jenisEvent' => $this->jenisEvent?->brief(),
            'mula' => $this->mula->toIso8601String(),
            'tamat' => $this->tamat->toIso8601String(),
            'daerah' => $this->daerah?->brief(),
            'lokasi' => $this->lokasi?->brief(),
            'tempat' => $this->tempat,
            'status' => $this->status->value,
            'pic' => $person($this->pic),
        ];

        if (! $detail) {
            return $out;
        }

        $laporan = $this->laporan;

        return $out + [
            'penganjur' => $this->penganjur,
            'sasaranPeserta' => $this->sasaran_peserta,
            'barangDiperlukan' => $this->barang_diperlukan,
            'catatan' => $this->catatan,
            'sebab' => $this->sebab,
            'pegawai' => $this->pegawai->sortBy('name')->map($person)->values()->all(),
            'diciptaOleh' => $person($this->pencipta),
            'disemakOleh' => $person($this->penyemak),
            'disemakPada' => $this->disemak_pada?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
            'laporan' => $laporan ? [
                'pesertaSebenar' => $laporan->peserta_sebenar,
                'ringkasan' => $laporan->ringkasan,
                'isu' => $laporan->isu,
                'dihantarOleh' => $person($laporan->penghantar),
                'dihantarPada' => $laporan->created_at->toIso8601String(),
            ] : null,
            'kebenaran' => [
                'edit' => $this->canEdit($viewer),
                'semak' => $this->canReview($viewer),
                'batal' => $this->canCancel($viewer),
                'laporan' => $this->canReport($viewer),
            ],
        ];
    }
}
