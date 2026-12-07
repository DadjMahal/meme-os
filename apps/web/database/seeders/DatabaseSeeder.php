<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     *
     * MEME OS has no public registration (task W-003): accounts are created here only.
     */
    public function run(): void
    {
        $this->call(DemoUsersSeeder::class);
    }
}
