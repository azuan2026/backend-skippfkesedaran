<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(ReferenceSeeder::class);

        if (config('auth.dev_login')) {
            $this->call(DevUserSeeder::class);
        }
    }
}
