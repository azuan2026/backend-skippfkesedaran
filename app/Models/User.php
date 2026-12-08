<?php

namespace App\Models;

use App\Enums\Role;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property string $id
 * @property string $name
 * @property string $email
 * @property string|null $google_id
 * @property string|null $avatar
 * @property UserStatus $status
 * @property string|null $jawatan
 * @property string|null $gred
 * @property string|null $cawangan_id
 * @property Carbon $created_at
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUlids, Notifiable;

    protected $fillable = ['name', 'email', 'google_id', 'avatar', 'status', 'jawatan', 'gred', 'cawangan_id', 'email_verified_at'];

    protected $hidden = ['remember_token', 'google_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'status' => UserStatus::class,
        ];
    }

    /** Tiada kata laluan: login hanya melalui Google (moh.gov.my). */
    public function getAuthPassword(): string
    {
        return '';
    }

    /** @return HasMany<UserRole, $this> */
    public function roleRows(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /** @return BelongsTo<Cawangan, $this> */
    public function cawangan(): BelongsTo
    {
        return $this->belongsTo(Cawangan::class);
    }

    /** @return list<string> */
    public function roles(): array
    {
        return $this->roleRows->map(fn (UserRole $r) => $r->role->value)->values()->all();
    }

    public function hasRole(Role ...$roles): bool
    {
        return $this->roleRows->contains(fn (UserRole $r) => in_array($r->role, $roles, true));
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Aktif;
    }

    /**
     * Ganti semua peranan pengguna.
     *
     * @param  list<Role|string>  $roles
     */
    public function syncRoles(array $roles): void
    {
        $values = array_values(array_unique(array_map(fn ($r) => $r instanceof Role ? $r->value : $r, $roles)));
        DB::transaction(function () use ($values) {
            $this->roleRows()->delete();
            foreach ($values as $role) {
                $this->roleRows()->create(['role' => $role]);
            }
        });
        $this->unsetRelation('roleRows');
    }

    /** Tamatkan semua sesi aktif pengguna ini (driver sesi database). */
    public function terminateSessions(): void
    {
        DB::table(config('session.table', 'sessions'))->where('user_id', $this->id)->delete();
    }

    /** @return array<string, mixed> */
    public function toAdminApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'image' => $this->avatar,
            'status' => $this->status->value,
            'jawatan' => $this->jawatan,
            'gred' => $this->gred,
            'createdAt' => $this->created_at->toIso8601String(),
            'roles' => $this->roles(),
        ];
    }
}
