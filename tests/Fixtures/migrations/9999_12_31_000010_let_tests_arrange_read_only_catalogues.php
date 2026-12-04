<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Test-only (loaded by RefreshPostgresDatabase, never in production): the
 * test login gasflow_test may arrange the catalogues the runtime role only
 * reads, inside the test's own transaction (a status added as data, a
 * transition that asks for a reason, a provider or feature to refer to). The runtime role gasflow_app keeps no
 * such grant; tests of that run after useAppRole().
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT INSERT, UPDATE, DELETE ON status_definitions, status_transitions TO gasflow_test;
            GRANT INSERT, DELETE ON feature_catalog, integration_providers TO gasflow_test;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE INSERT, UPDATE, DELETE ON status_definitions, status_transitions FROM gasflow_test;
            REVOKE INSERT, DELETE ON feature_catalog, integration_providers FROM gasflow_test;
            SQL);
    }
};
