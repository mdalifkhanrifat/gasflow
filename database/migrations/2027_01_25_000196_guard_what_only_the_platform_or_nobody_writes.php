<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The security review (Phase 11F, design V7.88). Measured before, inside the
 * database as the runtime role: a member without any permission could change
 * the languages and the setup areas of everybody, write an API token for
 * another user, and rewrite the list of migrations. No API path leads there,
 * so this is the second wall.
 *
 * - Languages and setup areas are shared catalogues like the others (V7.36):
 *   written only with platform.catalogue.manage.
 * - The application makes no API tokens and runs no migration: read only.
 */
return new class extends Migration
{
    private const array CATALOGUES = ['setup_area_catalog', 'supported_locales'];

    public function up(): void
    {
        foreach (self::CATALOGUES as $table) {
            LifecycleSchema::requirePermission($table, 'platform.catalogue.manage', ['INSERT', 'UPDATE', 'DELETE']);
        }
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON migrations, personal_access_tokens FROM gasflow_app, gasflow_maintenance');
    }

    public function down(): void
    {
        DB::statement('GRANT INSERT, UPDATE, DELETE ON migrations, personal_access_tokens TO gasflow_app, gasflow_maintenance');
        foreach (self::CATALOGUES as $table) {
            DB::statement("DROP TRIGGER trg_{$table}_perm_platform_catalogue_manage ON {$table}");
        }
    }
};
