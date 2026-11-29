<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The RBAC catalogue (roles, permissions and the role_permissions matrix) is
 * read at runtime and changed only by a migration (owner decision D62-1,
 * design V7.30; design 01 §12.1: authorization is not dynamic). Any signed-in
 * request could otherwise grant a role a permission for every organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE INSERT, UPDATE, DELETE, TRUNCATE ON roles, permissions, role_permissions
              FROM gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT INSERT, UPDATE, DELETE ON roles, permissions, role_permissions
              TO gasflow_app, gasflow_maintenance;
            SQL);
    }
};
