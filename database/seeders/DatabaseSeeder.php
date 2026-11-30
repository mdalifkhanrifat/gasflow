<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds demo data for local development only (DemoSeeder refuses anywhere
 * else). Data every environment needs (statuses, catalogues, permissions,
 * roles) comes from the migrations (D53).
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(DemoSeeder::class);
    }
}
