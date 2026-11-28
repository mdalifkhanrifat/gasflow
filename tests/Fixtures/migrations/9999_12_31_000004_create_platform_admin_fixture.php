<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Test-only (loaded by RefreshPostgresDatabase, never in production): one
 * committed platform super admin. Under row-level security only a super admin
 * creates organizations and users (D59), so tests that arrange them on another
 * connection, such as the operator's, act as this user (actAsPlatformAdmin()).
 *
 * The owner writes it with FORCE switched off for the moment, as a table owner
 * then bypasses the policies, and puts back exactly what was there before (so
 * a migration that forgot FORCE is still caught by the policy tests).
 */
return new class extends Migration
{
    public const string EMAIL = 'platform-admin@fixture.test';

    private const array TABLES = ['users', 'platform_user_roles'];

    public function up(): void
    {
        $forced = [];
        foreach (self::TABLES as $table) {
            $forced[$table] = (bool) DB::scalar('select relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
            DB::statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        }

        $userId = DB::table('users')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'name' => 'Fixture platform admin',
            'email' => self::EMAIL,
            'password' => 'not-a-real-hash',
        ]);
        DB::table('platform_user_roles')->insert([
            'user_id' => $userId,
            'role_id' => DB::table('roles')->where('code', 'platform.super_admin')->value('id'),
        ]);

        foreach (array_keys(array_filter($forced)) as $table) {
            DB::statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
    }

    public function down(): void
    {
        // Users are never hard-deleted; migrate:fresh drops the whole schema.
    }
};
