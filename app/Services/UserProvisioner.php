<?php

namespace App\Services;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Cari atau daftar pengguna semasa log masuk, dengan semua peraturan akses:
 * - Hanya emel domain yang dibenarkan (padanan tepat).
 * - Pengguna baharu → `menunggu`, kecuali emel dalam SUPERADMIN_EMAILS → `aktif` + superadmin.
 * - Pengguna `nyahaktif` tidak boleh log masuk.
 */
class UserProvisioner
{
    public static function isAllowedEmail(?string $email, ?string $domain = null): bool
    {
        $domain = strtolower($domain ?? config('auth.allowed_email_domain'));
        if (! $email) {
            return false;
        }
        $parts = explode('@', strtolower(trim($email)));

        return count($parts) === 2 && $parts[0] !== '' && $parts[1] === $domain;
    }

    /** @return list<string> */
    public static function superadminEmails(): array
    {
        $list = array_map(fn ($e) => strtolower(trim($e)), explode(',', (string) config('auth.superadmin_emails')));

        return array_values(array_filter($list));
    }

    /**
     * @param  array{name?: string|null, avatar?: string|null, google_id?: string|null}  $profile
     *
     * @throws LoginRejected
     */
    public function resolve(string $email, array $profile = []): User
    {
        $email = strtolower(trim($email));

        if (! self::isAllowedEmail($email)) {
            throw new LoginRejected('domain_not_allowed', 'Hanya emel @'.config('auth.allowed_email_domain').' dibenarkan.');
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            $user = $this->register($email, $profile);
        } else {
            // Kemas kini maklumat profil dari Google (tanpa menyentuh status/peranan).
            $user->fill(array_filter([
                'google_id' => $profile['google_id'] ?? null,
                'avatar' => $profile['avatar'] ?? null,
            ]))->save();
        }

        if ($user->status === UserStatus::Nyahaktif) {
            throw new LoginRejected('akaun_nyahaktif', 'Akaun anda telah dinyahaktif. Sila hubungi pentadbir.');
        }

        return $user;
    }

    /** @param  array{name?: string|null, avatar?: string|null, google_id?: string|null}  $profile */
    private function register(string $email, array $profile): User
    {
        $isSuper = in_array($email, self::superadminEmails(), true);

        return DB::transaction(function () use ($email, $profile, $isSuper) {
            $user = User::create([
                'email' => $email,
                'name' => $profile['name'] ?: explode('@', $email)[0],
                'avatar' => $profile['avatar'] ?? null,
                'google_id' => $profile['google_id'] ?? null,
                'status' => $isSuper ? UserStatus::Aktif : UserStatus::Menunggu,
                'cawangan_id' => config('auth.default_cawangan_id'),
                'email_verified_at' => now(),
            ]);

            if ($isSuper) {
                $user->syncRoles([Role::Superadmin, Role::Pegawai]);
            }

            AuditLog::record($user->id, 'pengguna.daftar', 'user', $user->id, ['email' => $email]);

            return $user;
        });
    }
}
