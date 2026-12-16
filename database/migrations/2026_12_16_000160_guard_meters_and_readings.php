<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who writes meters, readings and reconciliation (owner decision D83, design
 * V7.52, Phase 7A). Measured before: every member of the owner, also without
 * a role, and a grantee under a read-only grant added and changed meters,
 * placed them, opened reading periods and submitted and approved readings,
 * in every building they reached; a meter moved to another building and
 * changed its type.
 *
 * - Each write needs its permission (000159) in the row's building, found
 *   through the parent where the table has no building column.
 * - The building's owner writes; under a grant, building_manager writes as a
 *   manager does and meter_reader only enters readings. Other grants read.
 * - A row stays with its building, meter, flat, period or reading, and a
 *   meter keeps its type: a mistake is deleted or ended and entered again.
 *
 * Who approves (the transition codes) is asked by the application, as every
 * transition permission (V7.26). The readings' own values (previous reading,
 * consumption, who submitted) and deleted parents follow in 7C and 7E.
 */
return new class extends Migration
{
    private const array WRITES = ['INSERT', 'UPDATE'];

    /** Table => permission, who may write besides the owner, building or parent column, parent table, columns that stay. */
    private const array METERING_RECORDS = [
        'meters' => ['meter.manage', ['building_manager'], 'building_id', null, ['building_id', 'meter_type']],
        'meter_assignments' => ['meter.manage', ['building_manager'], 'building_id', null, ['building_id', 'meter_id', 'flat_id']],
        'meter_occupancy_assignments' => ['meter.manage', ['building_manager'], 'meter_assignment_id', 'meter_assignments',
            ['meter_assignment_id', 'flat_occupancy_id', 'flat_id']],
        'meter_events' => ['meter.manage', ['building_manager'], 'meter_id', 'meters', ['meter_id']],
        'reading_periods' => ['reading_period.manage', ['building_manager'], 'building_id', null, ['building_id']],
        'meter_readings' => ['reading.submit', ['building_manager', 'meter_reader'], 'building_id', null,
            ['building_id', 'reading_period_id', 'meter_id']],
        'meter_reading_revisions' => ['meter_reading.revise', ['building_manager'], 'meter_reading_id', 'meter_readings', ['meter_reading_id']],
        'reading_approvals' => ['meter_reading.approve', ['building_manager'], 'meter_reading_id', 'meter_readings', ['meter_reading_id']],
        'meter_reconciliations' => ['reconciliation.review', ['building_manager'], 'building_id', null,
            ['building_id', 'reading_period_id', 'main_meter_id']],
    ];

    public function up(): void
    {
        foreach (self::METERING_RECORDS as $table => [$code, $accessRoles, $column, $parent, $fixed]) {
            LifecycleSchema::requirePermission($table, $code, self::WRITES, $column, $parent);
            LifecycleSchema::requireBuildingAccess($table, self::WRITES, $accessRoles, $column, $parent);
            LifecycleSchema::freezeColumns($table, $fixed, editableStatuses: [], name: 'parent');
        }
    }

    public function down(): void
    {
        foreach (self::METERING_RECORDS as $table => [$code]) {
            foreach (['perm_'.str_replace('.', '_', $code), 'building_access', 'freeze_parent'] as $rule) {
                DB::statement(sprintf('drop trigger if exists %s on %s', "trg_{$table}_{$rule}", $table));
            }
        }
    }
};
