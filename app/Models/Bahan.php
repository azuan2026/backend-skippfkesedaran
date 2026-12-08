<?php

namespace App\Models;

use App\Enums\BahanStatus;
use App\Enums\JenisBahan;
use App\Enums\Role;
use App\Services\BahanStorage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $cawangan_id
 * @property string $tajuk
 * @property JenisBahan $jenis
 * @property string|null $keterangan
 * @property string|null $event_id
 * @property Carbon $tarikh
 * @property int $daerah_id
 * @property int|null $lokasi_id
 * @property string|null $tempat
 * @property bool|null $kebenaran_gambar
 * @property BahanStatus $status
 * @property string|null $sebab
 * @property string $storage_key
 * @property string $nama_fail
 * @property string $mime
 * @property int $saiz
 * @property string|null $upload_id
 * @property string $media_status
 * @property string|null $thumbnail_key
 * @property string|null $preview_key
 * @property int|null $lebar
 * @property int|null $tinggi
 * @property string|null $durasi
 * @property int $bil_paparan
 * @property int $bil_muat_turun
 * @property string $dimuat_naik_oleh
 * @property string|null $disemak_oleh
 * @property Carbon|null $disemak_pada
 * @property Carbon|null $dihantar_pada
 * @property Carbon $created_at
 */
class Bahan extends Model
{
    use HasUlids, SoftDeletes;

    protected $table = 'bahan';

    public const WITH_LIST = ['event:id,nama', 'daerah', 'kategori', 'pemuatNaik:id,name,email'];

    public const WITH_DETAIL = [...self::WITH_LIST, 'lokasi', 'pegawai', 'penyemak'];

    protected $fillable = [
        'cawangan_id', 'tajuk', 'jenis', 'keterangan', 'event_id', 'tarikh', 'daerah_id', 'lokasi_id', 'tempat',
        'kebenaran_gambar', 'status', 'sebab', 'storage_key', 'nama_fail', 'mime', 'saiz', 'upload_id',
        'media_status', 'thumbnail_key', 'preview_key', 'lebar', 'tinggi', 'durasi',
        'dimuat_naik_oleh', 'disemak_oleh', 'disemak_pada', 'dihantar_pada',
    ];

    protected function casts(): array
    {
        return [
            'jenis' => JenisBahan::class,
            'status' => BahanStatus::class,
            'tarikh' => 'date',
            'disemak_pada' => 'datetime',
            'dihantar_pada' => 'datetime',
            'kebenaran_gambar' => 'boolean',
            'saiz' => 'integer',
            'durasi' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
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
    public function pemuatNaik(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dimuat_naik_oleh');
    }

    /** @return BelongsTo<User, $this> */
    public function penyemak(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disemak_oleh');
    }

    /** @return BelongsToMany<User, $this> */
    public function pegawai(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'bahan_pegawai');
    }

    /** @return BelongsToMany<KategoriBahan, $this> */
    public function kategori(): BelongsToMany
    {
        return $this->belongsToMany(KategoriBahan::class, 'bahan_kategori');
    }

    public static function isApprover(User $user): bool
    {
        return $user->hasRole(Role::Penyelaras, Role::Superadmin);
    }

    public function isOwner(User $user): bool
    {
        return $this->dimuat_naik_oleh === $user->id;
    }

    public function canView(User $user): bool
    {
        return $this->status === BahanStatus::Diluluskan || self::isApprover($user) || $this->isOwner($user);
    }

    public function canEdit(User $user): bool
    {
        if (self::isApprover($user)) {
            return true;
        }

        return $this->isOwner($user) && $this->status !== BahanStatus::Diluluskan;
    }

    public function canReview(User $user): bool
    {
        return self::isApprover($user) && $this->status === BahanStatus::Menunggu;
    }

    public function canDelete(User $user): bool
    {
        return self::isApprover($user) || ($this->isOwner($user) && $this->status !== BahanStatus::Diluluskan);
    }

    /** Fail boleh dibuka (upload siap). */
    public function hasFile(): bool
    {
        return $this->status !== BahanStatus::Draf;
    }

    /**
     * @param  Builder<Bahan>  $query
     * @return Builder<Bahan>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $query->where('cawangan_id', Event::cawanganOf($user));
        if (self::isApprover($user)) {
            return $query;
        }

        return $query->where(fn (Builder $w) => $w
            ->where('status', BahanStatus::Diluluskan->value)
            ->orWhere('dimuat_naik_oleh', $user->id));
    }

    /** Nama fail semasa dimuat turun: tajuk + sambungan asal. */
    public function downloadName(): string
    {
        $ext = pathinfo($this->nama_fail, PATHINFO_EXTENSION) ?: ($this->jenis->extensionFor($this->mime) ?? 'bin');
        $base = trim((string) preg_replace('/[^\pL\pN\-_. ]+/u', '', $this->tajuk)) ?: 'bahan';

        return mb_substr($base, 0, 120).'.'.strtolower($ext);
    }

    public function recordAccess(User $user, string $jenis): void
    {
        $this->newQuery()->whereKey($this->id)->increment($jenis === 'paparan' ? 'bil_paparan' : 'bil_muat_turun');
        DB::table('bahan_akses')->insert(['bahan_id' => $this->id, 'user_id' => $user->id, 'jenis' => $jenis, 'created_at' => now()]);
    }

    /** @return array<string, mixed> */
    public function toApi(User $viewer, bool $detail = false): array
    {
        $storage = app(BahanStorage::class);
        $person = fn (?User $u) => $u ? ['id' => $u->id, 'name' => $u->name, 'email' => $u->email] : null;
        $ready = $this->hasFile();

        $out = [
            'id' => $this->id,
            'tajuk' => $this->tajuk,
            'jenis' => $this->jenis->value,
            'status' => $this->status->value,
            'tarikh' => $this->tarikh->toDateString(),
            'event' => $this->event ? ['id' => $this->event->id, 'nama' => $this->event->nama] : null,
            'daerah' => $this->daerah?->brief(),
            'kategori' => $this->kategori->sortBy('nama')->map(fn ($k) => ['id' => $k->id, 'nama' => $k->nama])->values()->all(),
            'fail' => ['nama' => $this->nama_fail, 'mime' => $this->mime, 'saiz' => $this->saiz],
            'media' => [
                'status' => $this->media_status,
                'lebar' => $this->lebar,
                'tinggi' => $this->tinggi,
                'durasi' => $this->durasi !== null ? (float) $this->durasi : null,
            ],
            'thumbnailUrl' => $ready && $this->thumbnail_key ? $storage->presignGet($this->thumbnail_key) : null,
            'dimuatNaikOleh' => $person($this->pemuatNaik),
            'bilPaparan' => $this->bil_paparan,
            'bilMuatTurun' => $this->bil_muat_turun,
            'createdAt' => $this->created_at->toIso8601String(),
        ];

        if (! $detail) {
            return $out;
        }

        // Fail untuk paparan dalam pelayar: preview video (jika ada) atau fail asal.
        $viewUrl = null;
        if ($ready) {
            $viewUrl = $this->preview_key
                ? $storage->presignGet($this->preview_key, null, 'video/mp4')
                : $storage->presignGet($this->storage_key, null, $this->mime);
        }

        return $out + [
            'keterangan' => $this->keterangan,
            'lokasi' => $this->lokasi?->brief(),
            'tempat' => $this->tempat,
            'kebenaranGambar' => $this->kebenaran_gambar,
            'sebab' => $this->sebab,
            'pegawai' => $this->pegawai->sortBy('name')->map($person)->values()->all(),
            'disemakOleh' => $person($this->penyemak),
            'disemakPada' => $this->disemak_pada?->toIso8601String(),
            'dihantarPada' => $this->dihantar_pada?->toIso8601String(),
            'lihatUrl' => $viewUrl,
            'kebenaran' => [
                'edit' => $this->canEdit($viewer),
                'semak' => $this->canReview($viewer),
                'padam' => $this->canDelete($viewer),
                'muatTurun' => $ready && $this->canView($viewer),
            ],
        ];
    }
}
