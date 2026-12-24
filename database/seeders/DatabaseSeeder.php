<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Intentionally empty. Production-compatible bootstrap is explicit and
        // interactive: php artisan clinic:bootstrap-admin. Demo users must never
        // be introduced by a generic migrate --seed deployment command.
    }
}
