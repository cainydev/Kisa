<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed a local development database with generic sample data.
     */
    public function run(): void
    {
        if (app()->environment('local')) {
            $this->call(UserSeeder::class);
            $this->call(DevelopmentSeeder::class);
        }
    }
}
