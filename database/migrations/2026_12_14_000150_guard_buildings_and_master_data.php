<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who writes buildings and their master data (owner decision D81, design
 * V7.44). Measured before: every member of the owner, and every member of a
 * grantee whatever its grant says, wrote all of it.
 *
 * - Each write needs its permission (000147), in the row's building; a
 *   customer has no building, so a role in any building counts (000148).
 * - Flats, occupancies and setup are written by the building's owner or under
 *   a building_manager grant, ownership and the gas vendor by the owner only
 *   (000149). Other grants only read; a later module names its own roles.
 * - A row stays with its building (an occupancy with its flat and customer):
 *   the permission is checked in one building, so a row may not be pulled
 *   into it from another.
 * - Pipeline zones and setup tasks need module.system_setup.
 */
return new class extends Migration
{
    private const array WRITES = ['INSERT', 'UPDATE'];

    /** Table => permission, who may write besides the owner, building column, parent table, columns that stay. */
    private const array BUILDING_RECORDS = [
        'flats' => ['flat.manage', ['building_manager'], 'building_id', null, ['building_id']],
        'flat_occupancies' => ['occupancy.manage', ['building_manager'], 'flat_id', 'flats', ['flat_id', 'customer_id']],
        'building_ownerships' => ['ownership.manage', [], 'building_id', null, ['building_id']],
        'building_vendor_assignments' => ['ownership.manage', [], 'building_id', null, ['building_id']],
        'pipeline_zones' => ['setup.manage', ['building_manager'], 'building_id', null, ['building_id']],
        'building_setup_tasks' => ['setup.manage', ['building_manager'], 'building_id', null, ['building_id']],
    ];

    private const array SETUP_TABLES = ['pipeline_zones', 'building_setup_tasks'];

    public function up(): void
    {
        LifecycleSchema::requirePermission('buildings', 'building.create', ['INSERT']);
        LifecycleSchema::requirePermission('buildings', 'building.update', ['UPDATE'], 'id');
        LifecycleSchema::requirePermission('customers', 'customer.manage', self::WRITES, LifecycleSchema::ANY_BUILDING);

        foreach (self::BUILDING_RECORDS as $table => [$code, $accessRoles, $column, $parent, $fixed]) {
            LifecycleSchema::requirePermission($table, $code, self::WRITES, $column, $parent);
            LifecycleSchema::requireBuildingAccess($table, self::WRITES, $accessRoles, $column, $parent);
            LifecycleSchema::freezeColumns($table, $fixed, editableStatuses: [], name: 'parent');
        }

        foreach (self::SETUP_TABLES as $table) {
            LifecycleSchema::requireFeature($table, 'module.system_setup', self::WRITES);
        }
    }

    public function down(): void
    {
        $triggers = [
            ['buildings', 'perm_building_create'],
            ['buildings', 'perm_building_update'],
            ['customers', 'perm_customer_manage'],
        ];
        foreach (self::BUILDING_RECORDS as $table => [$code]) {
            array_push($triggers, [$table, 'perm_'.str_replace('.', '_', $code)], [$table, 'building_access'], [$table, 'freeze_parent']);
        }
        foreach (self::SETUP_TABLES as $table) {
            $triggers[] = [$table, 'feature_module_system_setup'];
        }

        foreach ($triggers as [$table, $rule]) {
            DB::statement("DROP TRIGGER IF EXISTS trg_{$table}_{$rule} ON {$table}");
        }
    }
};
