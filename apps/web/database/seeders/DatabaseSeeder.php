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
        // A-010 (ADR-0021): the AI catalog holds exactly one provider, and it has no key.
        $this->call(AiCatalogSeeder::class);
    }
}
