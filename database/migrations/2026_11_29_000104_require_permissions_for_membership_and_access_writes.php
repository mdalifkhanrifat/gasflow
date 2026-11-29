<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who may change who works where (owner decision D62-2, design V7.30): the
 * database refuses these writes without the permission, so a bug in the
 * application cannot let a member make themselves an admin, add any user to
 * the organization or hand out building roles. Row-level security still
 * keeps each write inside the context organization.
 *
 * Joining an organization by invitation, and creating the first admin of a
 * new organization, come with their pages (Phase 4E).
 */
return new class extends Migration
{
    private const array RULES = [
        ['organization_memberships', 'membership.invite', ['INSERT'], null, null],
        ['organization_memberships', 'membership.update', ['UPDATE'], null, null],
        ['membership_roles', 'membership.assign_role', ['INSERT', 'UPDATE', 'DELETE'], null, null],
        ['building_memberships', 'building_membership.assign', ['INSERT', 'UPDATE'], 'building_id', null],
        ['building_membership_roles', 'building_membership.assign', ['INSERT', 'UPDATE', 'DELETE'], 'building_membership_id', 'building_memberships'],
        ['building_access_grants', 'building_access.grant', ['INSERT'], null, null],
        ['building_access_grants', 'building_access.revoke', ['UPDATE'], null, null],
    ];

    public function up(): void
    {
        foreach (self::RULES as [$table, $code, $operations, $buildingColumn, $parentTable]) {
            LifecycleSchema::requirePermission($table, $code, $operations, $buildingColumn, $parentTable);
        }
    }

    public function down(): void
    {
        foreach (self::RULES as [$table, $code]) {
            DB::statement(sprintf('DROP TRIGGER IF EXISTS %s ON %s', 'trg_'.$table.'_perm_'.str_replace('.', '_', $code), $table));
        }
    }
};
