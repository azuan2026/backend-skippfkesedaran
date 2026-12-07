<?php

namespace Database\Factories;

use App\Enums\Role;
use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => Str::lower(Str::random(10)).'@moh.gov.my',
            'status' => UserStatus::Aktif,
            'cawangan_id' => 'cpf-pahang',
            'email_verified_at' => now(),
            'remember_token' => Str::random(10),
        ];
    }

    public function menunggu(): static
    {
        return $this->state(['status' => UserStatus::Menunggu]);
    }

    public function nyahaktif(): static
    {
        return $this->state(['status' => UserStatus::Nyahaktif]);
    }

    public function withRoles(Role ...$roles): static
    {
        return $this->afterCreating(fn (User $u) => $u->syncRoles($roles));
    }
}
