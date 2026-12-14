<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The platform super admin sees everything in every organization, personal
 * data included, and gives any member a role (owner decision D82, design
 * V7.45). Every other write inside an organization stays with its own people.
 *
 * A module that adds a view code gives it to the super admin in its own
 * migration; SystemPermissionsAndRolesTest fails when one is forgotten.
 */
return new class extends Migration
{
    private const array CODES = [
        'building_access.view', 'building_membership.view', 'customer.view',
        'occupancy.view', 'ownership.view', 'subscription.view',
        'membership.assign_role',
    ];

    public function up(): void
    {
        DB::table('role_permissions')->insertUsing(['role_id', 'permission_id'], $this->matrixRows());
    }

    public function down(): void
    {
        DB::table('role_permissions')
            ->whereIn('role_id', DB::table('roles')->select('id')->where('code', 'platform.super_admin'))
            ->whereIn('permission_id', DB::table('permissions')->select('id')->whereIn('code', self::CODES))
            ->delete();
    }

    private function matrixRows(): Builder
    {
        return DB::table('roles')->crossJoin('permissions')
            ->select('roles.id as role_id', 'permissions.id as permission_id')
            ->where('roles.code', 'platform.super_admin')
            ->whereIn('permissions.code', self::CODES);
    }
};
