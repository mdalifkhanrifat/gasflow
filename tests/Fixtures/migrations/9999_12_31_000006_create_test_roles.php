<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only roles (loaded by RefreshPostgresDatabase, never in production):
 * one per scope, holding no permission. The runtime cannot write the RBAC
 * catalogue (D62-1), so tests take these from TestRecords::role().
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO roles(code, name, scope) VALUES
              ('platform.test_role',     'Platform test role',     'platform'),
              ('organization.test_role', 'Organization test role', 'organization'),
              ('building.test_role',     'Building test role',     'building');
            SQL);
    }

    public function down(): void
    {
        // migrate:fresh drops the whole schema.
    }
};
