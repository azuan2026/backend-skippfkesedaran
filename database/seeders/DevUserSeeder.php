<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Seeder;

/** Pengguna dev untuk demo & ujian E2E. Hanya dijalankan bila DEV_LOGIN aktif (bukan produksi). */
class DevUserSeeder extends Seeder
{
    public const USERS = [
        ['superadmin.dev@moh.gov.my', 'Superadmin Dev', [Role::Superadmin, Role::Pegawai]],
        ['penyelaras.dev@moh.gov.my', 'Penyelaras Dev', [Role::Penyelaras, Role::Pegawai]],
        ['stor.dev@moh.gov.my', 'Pengurus Stor Dev', [Role::PengurusStor, Role::Pegawai]],
        ['pegawai.dev@moh.gov.my', 'Pegawai Dev', [Role::Pegawai]],
    ];

    public function run(): void
    {
        foreach (self::USERS as [$email, $name, $roles]) {
            $user = User::firstOrCreate(['email' => $email], [
                'name' => $name,
                'status' => UserStatus::Aktif,
                'cawangan_id' => config('auth.default_cawangan_id'),
                'email_verified_at' => now(),
            ]);
            $user->syncRoles($roles);
        }
    }
}
