<?php

namespace App\Services\Lifecycle;

use App\Enums\Lifecycle\HardDeletePolicy;
use App\Enums\Lifecycle\RecordClass;
use App\Enums\Lifecycle\SoftDeletePolicy;
use Illuminate\Support\Facades\DB;

/**
 * Migration helper: joins a table to the universal record lifecycle.
 *
 * Every create_* migration ends with one call:
 *
 *     LifecycleSchema::attach('buildings', module: 'buildings', class: RecordClass::Master);
 *
 * It calls the PostgreSQL function lifecycle_attach(), which registers the
 * table in lifecycle_entities, adds the lifecycle columns, checks, live-row
 * index and triggers. Running it again only updates the registered policy.
 *
 * Must run as the owner role (migrations use the pgsql_migrations connection).
 */
final class LifecycleSchema
{
    /** The building column of requirePermission() for a table without one: a role in any building counts. */
    public const string ANY_BUILDING = '*';

    public static function attach(
        string $table,
        string $module,
        RecordClass $class,
        SoftDeletePolicy $softDelete = SoftDeletePolicy::Allowed,
        HardDeletePolicy $hardDelete = HardDeletePolicy::Forbidden,
        bool $enforceTransitions = false,
        string $defaultStatus = 'active',
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_attach(?::text, ?::text, ?::text, ?::text, ?::text, ?::boolean, ?::text)',
            [
                $table,
                $module,
                $class->value,
                $softDelete->value,
                $hardDelete->value,
                $enforceTransitions,
                $defaultStatus,
            ],
        );
    }

    /**
     * Freezes the rows of a table once their parent is closed: no insert and
     * no update while the parent has one of the given statuses (only the
     * maintenance override may still correct them).
     *
     *     LifecycleSchema::freezeWhenParentClosed('meter_readings', parent: 'reading_periods',
     *         foreignKey: 'reading_period_id', closedStatuses: ['approved', 'locked', 'cancelled']);
     *
     * Calls the PostgreSQL function lifecycle_freeze_with_parent(), which
     * checks the parent, column and statuses and creates the trigger
     * trg_<table>_closed_parent. Run it after the parent's statuses exist.
     *
     * @param  list<string>  $closedStatuses  at least one (checked by the database)
     */
    public static function freezeWhenParentClosed(
        string $table,
        string $parent,
        string $foreignKey,
        array $closedStatuses,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_freeze_with_parent(?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $parent, $foreignKey, json_encode($closedStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Refuses new children once their parent is closed: an INSERT, or a move
     * to another parent, while the parent has one of the given statuses.
     * Existing children may still change (an invoice of a locked billing
     * cycle can still be paid); use freezeWhenParentClosed() to stop that too.
     *
     *     LifecycleSchema::refuseNewChildrenWhenParentClosed('invoices', parent: 'billing_cycles',
     *         foreignKey: 'billing_cycle_id', closedStatuses: ['approved', 'issued', 'locked']);
     *
     * Calls lifecycle_refuse_children_of_closed_parent(), which creates
     * trg_<table>_closed_parent_insert. Calling it again replaces the rule.
     *
     * @param  list<string>  $closedStatuses  at least one (checked by the database)
     */
    public static function refuseNewChildrenWhenParentClosed(
        string $table,
        string $parent,
        string $foreignKey,
        array $closedStatuses,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_refuse_children_of_closed_parent(?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $parent, $foreignKey, json_encode($closedStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Lets a row be written in the given statuses (every status when none
     * are given) only while its parent has one of the required statuses.
     * Checked when the row is created or changes its status or parent.
     *
     *     LifecycleSchema::requireParentStatus('billing_cycles', parent: 'reading_periods',
     *         foreignKey: 'reading_period_id', parentStatuses: ['approved', 'locked'],
     *         whenStatuses: ['calculating', 'review', 'approved', 'issued', 'locked']);
     *
     * Calls lifecycle_require_parent_status(), which creates
     * trg_<table>_parent_<name> (name defaults to the parent table). Calling
     * it again with the same name replaces the rule. A parent the row names by
     * another key than id (a catalogue's code) gives it as parentKey, through
     * lifecycle_require_parent_status_by_key(), which creates
     * trg_<table>_status_of_<name>, after the permission rule (V7.54).
     *
     *     LifecycleSchema::requireParentStatus('meters', parent: 'meter_type_catalog', foreignKey: 'meter_type',
     *         parentStatuses: ['active'], name: 'meter_type', parentKey: 'code');
     *
     * @param  list<string>  $parentStatuses  at least one
     * @param  list<string>  $whenStatuses  statuses of the row that need it; empty = all
     */
    public static function requireParentStatus(
        string $table,
        string $parent,
        string $foreignKey,
        array $parentStatuses,
        array $whenStatuses = [],
        ?string $name = null,
        ?string $connection = null,
        string $parentKey = 'id',
    ): void {
        if ($parentKey !== 'id') {
            DB::connection($connection)->statement(
                'select lifecycle_require_parent_status_by_key(?::text, ?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
                [$table, $name ?? $parent, $parent, $foreignKey, $parentKey, json_encode($parentStatuses, JSON_THROW_ON_ERROR), json_encode($whenStatuses, JSON_THROW_ON_ERROR)],
            );

            return;
        }

        DB::connection($connection)->statement(
            'select lifecycle_require_parent_status(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name ?? $parent, $parent, $foreignKey, json_encode($parentStatuses, JSON_THROW_ON_ERROR), json_encode($whenStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Lets a parent enter the given statuses only when every visible child
     * has one of the allowed statuses.
     *
     *     LifecycleSchema::requireChildrenStatus('billing_cycles', child: 'invoices',
     *         foreignKey: 'billing_cycle_id', whenStatuses: ['cancelled'], childStatuses: ['void']);
     *
     * Calls lifecycle_require_children_status(), which creates
     * trg_<parent>_children_<name> (name defaults to the child table). Calling
     * it again with the same name replaces the rule.
     *
     * @param  list<string>  $whenStatuses  statuses of the parent that need it
     * @param  list<string>  $childStatuses  allowed statuses of the children
     */
    public static function requireChildrenStatus(
        string $parent,
        string $child,
        string $foreignKey,
        array $whenStatuses,
        array $childStatuses,
        ?string $name = null,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_children_status(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$parent, $name ?? $child, $child, $foreignKey, json_encode($whenStatuses, JSON_THROW_ON_ERROR), json_encode($childStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Lets a parent enter the given statuses (created in them or moved into
     * them) only while it has a visible child, or one whose boolean
     * $childFlag column is true. Checked on entering only; keep the children
     * fixed afterwards with freezeWhenParentClosed() where that matters.
     *
     *     LifecycleSchema::requireChildren('plan_versions', child: 'plan_features',
     *         foreignKey: 'plan_version_id', whenStatuses: ['active'], childFlag: 'enabled');
     *
     * Calls lifecycle_require_children(), which creates
     * trg_<parent>_needs_<name> (name defaults to the child table). Calling
     * it again with the same name replaces the rule (V7.36).
     *
     * @param  list<string>  $whenStatuses  statuses of the parent that need a child
     */
    public static function requireChildren(
        string $parent,
        string $child,
        string $foreignKey,
        array $whenStatuses,
        ?string $childFlag = null,
        ?string $name = null,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_children(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), ?::text)',
            [$parent, $name ?? $child, $child, $foreignKey, json_encode($whenStatuses, JSON_THROW_ON_ERROR), $childFlag],
        );
    }

    /**
     * Refuses to hide (soft-delete) a parent while it has a visible child,
     * or one in the given statuses. Children are counted past row-level
     * security; only the maintenance override passes.
     *
     *     LifecycleSchema::refuseHidingWithChildren('buildings', child: 'flats', foreignKey: 'building_id');
     *
     * Calls lifecycle_refuse_hiding_with_children(), which creates
     * trg_<parent>_hide_<name> (name defaults to the child table). Calling it
     * again with the same name replaces the rule (V7.46). A parent the
     * children name by another key than id (a catalogue's code) gives it as
     * parentKey, through lifecycle_refuse_hiding_with_children_by_key(),
     * which creates trg_<parent>_used_by_<name> (V7.53).
     *
     *     LifecycleSchema::refuseHidingWithChildren('meter_type_catalog', child: 'meters',
     *         foreignKey: 'meter_type', parentKey: 'code');
     *
     * @param  list<string>  $childStatuses  statuses that block; empty = all
     */
    public static function refuseHidingWithChildren(
        string $parent,
        string $child,
        string $foreignKey,
        array $childStatuses = [],
        ?string $name = null,
        ?string $connection = null,
        string $parentKey = 'id',
    ): void {
        if ($parentKey !== 'id') {
            DB::connection($connection)->statement(
                'select lifecycle_refuse_hiding_with_children_by_key(?::text, ?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
                [$parent, $name ?? $child, $child, $foreignKey, $parentKey, json_encode($childStatuses, JSON_THROW_ON_ERROR)],
            );

            return;
        }

        DB::connection($connection)->statement(
            'select lifecycle_refuse_hiding_with_children(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$parent, $name ?? $child, $child, $foreignKey, json_encode($childStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Keeps rows the system relies on (named by key, as a catalogue's code
     * written in code): they are never switched off (is_active, by status
     * too), deleted or given another key; names and translations still
     * change. Only the maintenance override passes.
     *
     *     LifecycleSchema::retainRows('meter_type_catalog', keyColumn: 'code', keys: ['main'], name: 'main');
     *
     * Calls lifecycle_retain_rows(), which creates trg_<table>_retain_<name>,
     * after the permission rule (V7.53). Calling it again with the same name
     * replaces the rule.
     *
     * @param  list<string>  $keys  the rows to keep; each must exist
     */
    public static function retainRows(
        string $table,
        string $keyColumn,
        array $keys,
        string $name,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_retain_rows(?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, $keyColumn, json_encode($keys, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Refuses to hide a parent while it has a current or coming dated child:
     * one whose last day is empty or has not passed.
     *
     *     LifecycleSchema::refuseHidingWithCurrentChildren('flats', child: 'flat_occupancies',
     *         foreignKey: 'flat_id', untilColumn: 'valid_to');
     *
     * Calls lifecycle_refuse_hiding_with_current_children(), which creates
     * trg_<parent>_hide_<name> (name defaults to the child table) as
     * refuseHidingWithChildren() does (V7.47). With child statuses, only
     * children in them block (a cancelled one does not), through
     * lifecycle_refuse_hiding_with_current_children_in_status() (V7.51).
     *
     * @param  list<string>  $childStatuses  statuses that block; empty = all
     */
    public static function refuseHidingWithCurrentChildren(
        string $parent,
        string $child,
        string $foreignKey,
        string $untilColumn,
        ?string $name = null,
        ?string $connection = null,
        array $childStatuses = [],
    ): void {
        if ($childStatuses === []) {
            DB::connection($connection)->statement(
                'select lifecycle_refuse_hiding_with_current_children(?::text, ?::text, ?::text, ?::text, ?::text)',
                [$parent, $name ?? $child, $child, $foreignKey, $untilColumn],
            );

            return;
        }

        DB::connection($connection)->statement(
            'select lifecycle_refuse_hiding_with_current_children_in_status(?::text, ?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$parent, $name ?? $child, $child, $foreignKey, $untilColumn, json_encode($childStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Refuses a visible row under a hidden (soft-deleted) parent: a new one,
     * one moved there and one restored. Only the maintenance override passes.
     *
     *     LifecycleSchema::refuseChildrenOfHiddenParent('flats', parent: 'buildings', foreignKey: 'building_id');
     *
     * Calls lifecycle_refuse_children_of_hidden_parent(), which creates
     * trg_<table>_hidden_<parent> (trg_<table>_hidden_parent before V7.49), so
     * a table may have the rule for each of its parents. Calling it again
     * replaces the rule.
     */
    public static function refuseChildrenOfHiddenParent(
        string $table,
        string $parent,
        string $foreignKey,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_refuse_children_of_hidden_parent(?::text, ?::text, ?::text)',
            [$table, $parent, $foreignKey],
        );
    }

    /**
     * Lets a row point only at a parent of the organization the writer works
     * in (app_current_organization_id()): a foreign key also finds the rows
     * row-level security hides. Checked when the row is created or its
     * foreign key changes; the schema owner, maintenance and the override pass.
     *
     *     LifecycleSchema::requireOwnParent('flat_occupancies', parent: 'customers', foreignKey: 'customer_id',
     *         organizationColumn: 'tenant_organization_id', name: 'customer');
     *
     * Calls lifecycle_require_own_parent(), which creates trg_<table>_own_<name>.
     * Calling it again with the same name replaces the rule (V7.49).
     */
    public static function requireOwnParent(
        string $table,
        string $parent,
        string $foreignKey,
        string $organizationColumn,
        string $name,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_own_parent(?::text, ?::text, ?::text, ?::text, ?::text)',
            [$table, $name, $parent, $foreignKey, $organizationColumn],
        );
    }

    /**
     * Lets a row point only at a parent whose column has one of the given
     * values. Checked when the row is created or its foreign key changes.
     *
     *     LifecycleSchema::requireParentKind('building_vendor_assignments', parent: 'organizations',
     *         foreignKey: 'vendor_organization_id', column: 'organization_type', kinds: ['gas_vendor'], name: 'vendor');
     *
     * Calls lifecycle_require_parent_kind(), which creates
     * trg_<table>_kind_<name>. Calling it again with the same name replaces
     * the rule (V7.48).
     *
     * @param  list<string>  $kinds  at least one
     */
    public static function requireParentKind(
        string $table,
        string $parent,
        string $foreignKey,
        string $column,
        array $kinds,
        string $name,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_parent_kind(?::text, ?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, $parent, $foreignKey, $column, json_encode($kinds, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Keeps a dated row inside the days of its parent (an empty until is
     * open-ended), checked from both sides: the row when it is written, and
     * the parent when its days or status change, so the children end before
     * their parent does. In parentOpenStatuses the parent's last day is only
     * planned: an open-ended child may stay open past it.
     *
     *     LifecycleSchema::requireDatesWithinParent('meter_occupancy_assignments', parent: 'flat_occupancies',
     *         foreignKey: 'flat_occupancy_id', from: 'valid_from', until: 'valid_to', parentFrom: 'valid_from',
     *         parentUntil: 'valid_to', name: 'occupancy', parentOpenStatuses: ['active'], childStatuses: ['active']);
     *
     * Calls lifecycle_require_dates_within_parent(), which creates
     * trg_<table>_within_<name> and trg_<parent>_covers_<table> (so one rule
     * per pair of tables). Calling it again replaces the rule (V7.55).
     *
     * @param  list<string>  $parentOpenStatuses
     * @param  list<string>  $childStatuses  statuses of the row that count; empty = all
     */
    public static function requireDatesWithinParent(
        string $table,
        string $parent,
        string $foreignKey,
        string $from,
        string $until,
        string $parentFrom,
        string $parentUntil,
        string $name,
        array $parentOpenStatuses = [],
        array $childStatuses = [],
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_dates_within_parent(?::text, ?::text, ?::text, ?::text, ?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, $parent, $foreignKey, $from, $until, $parentFrom, $parentUntil,
                json_encode($parentOpenStatuses, JSON_THROW_ON_ERROR), json_encode($childStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Keeps the visible rows of a group that are in force on the same day
     * (from $from to $until, an empty until open-ended) at most $ceiling in
     * total. A row without an amount does not count.
     *
     *     LifecycleSchema::limitTotalOverTime('building_ownerships', group: 'building_id', amount: 'ownership_share',
     *         from: 'valid_from', until: 'valid_to', ceiling: 100, name: 'share');
     *
     * Calls lifecycle_limit_total_over_time(), which creates
     * trg_<table>_total_<name>. Calling it again with the same name replaces
     * the rule (V7.48).
     */
    public static function limitTotalOverTime(
        string $table,
        string $group,
        string $amount,
        string $from,
        string $until,
        int|float|string $ceiling,
        string $name,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_limit_total_over_time(?::text, ?::text, ?::text, ?::text, ?::text, ?::text, ?::numeric)',
            [$table, $name, $group, $amount, $from, $until, (string) $ceiling],
        );
    }

    /**
     * Freezes columns once a row leaves its editable statuses: an UPDATE that
     * changes one of them is refused while the row's current status is not
     * editable (only the maintenance override may still correct it).
     *
     *     LifecycleSchema::freezeColumns('tariff_versions', ['rate', 'unit'], editableStatuses: ['draft']);
     *
     * Calls the PostgreSQL function lifecycle_freeze_columns(), which checks
     * the table, columns and statuses and creates the trigger
     * trg_<table>_freeze_<name>. Use a different name for each column group
     * with its own editable statuses. With no editable status the columns are
     * frozen from the first write (a payment allocation never changes; it is
     * reversed instead):
     *
     *     LifecycleSchema::freezeColumns('payment_allocations', ['amount'], editableStatuses: [], name: 'written');
     *
     * @param  list<string>  $columns
     * @param  list<string>  $editableStatuses  empty = frozen once written
     */
    public static function freezeColumns(
        string $table,
        array $columns,
        array $editableStatuses,
        string $name = 'fields',
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_freeze_columns(?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, json_encode($columns, JSON_THROW_ON_ERROR), json_encode($editableStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Freezes some columns of a child once its parent has one of the given
     * statuses: an UPDATE that changes one of them is refused while the
     * row's parent is closed. The child's other columns (its status, what was
     * paid) still change. New children are a separate rule
     * (refuseNewChildrenWhenParentClosed()).
     *
     *     LifecycleSchema::freezeColumnsWithParent('installation_installments', parent: 'installation_agreements',
     *         foreignKey: 'installation_agreement_id', columns: ['amount', 'due_date'],
     *         closedStatuses: ['active', 'completed', 'defaulted', 'cancelled'], name: 'schedule');
     *
     * Calls lifecycle_freeze_columns_with_parent(), which checks the parent,
     * columns and statuses and creates trg_<table>_parent_freeze_<name>.
     * Calling it again with the same name replaces the rule.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $closedStatuses  at least one
     */
    public static function freezeColumnsWithParent(
        string $table,
        string $parent,
        string $foreignKey,
        array $columns,
        array $closedStatuses,
        string $name = 'fields',
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_freeze_columns_with_parent(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, $parent, $foreignKey, json_encode($columns, JSON_THROW_ON_ERROR), json_encode($closedStatuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Lets columns be written once: each may go from NULL to a value, and
     * from then on an UPDATE that changes it is refused (only the
     * maintenance override may still correct it).
     *
     *     LifecycleSchema::writeOnce('notifications', ['sent_at']);
     *
     * Calls the PostgreSQL function lifecycle_write_once(), which checks the
     * table and columns and creates the trigger trg_<table>_write_once_<name>.
     * Calling it again with the same name replaces the rule.
     *
     * @param  list<string>  $columns
     */
    public static function writeOnce(
        string $table,
        array $columns,
        string $name = 'fields',
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_write_once(?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, json_encode($columns, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Stamps a time column when a row reaches one of the statuses: on INSERT,
     * or on an UPDATE that changes the status, an empty column gets now(); a
     * value the caller gives is kept. Pair it with writeOnce() so the stamp
     * never changes afterwards (V7.40):
     *
     *     LifecycleSchema::stampWhenStatus('building_subscriptions', 'ended_at', ['cancelled', 'expired']);
     *
     * Calls the PostgreSQL function lifecycle_stamp_when_status(), which
     * checks the table, column and statuses and creates the trigger
     * trg_<table>_stamp_<column>. Calling it again replaces the rule.
     *
     * @param  list<string>  $statuses  at least one, defined for the table
     */
    public static function stampWhenStatus(string $table, string $column, array $statuses, ?string $connection = null): void
    {
        DB::connection($connection)->statement(
            'select lifecycle_stamp_when_status(?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $column, json_encode($statuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Stamps a "done by" column with the context user (app.user_id) when a
     * row reaches one of the statuses: on INSERT, or on an UPDATE that
     * changes the status, an empty column gets the user and a value naming
     * anyone else is refused. Without a user context a given value is kept
     * (schema owner, seeding); the maintenance override passes. Pair it with
     * stampWhenStatus() for the time and writeOnce() for both (V7.50):
     *
     *     LifecycleSchema::stampActorWhenStatus('building_setup_tasks', 'completed_by', ['completed']);
     *
     * Calls the PostgreSQL function lifecycle_stamp_actor_when_status(),
     * which checks the table, column and statuses and creates the trigger
     * trg_<table>_stamp_<column>. Calling it again replaces the rule.
     *
     * @param  list<string>  $statuses  at least one, defined for the table
     */
    public static function stampActorWhenStatus(string $table, string $column, array $statuses, ?string $connection = null): void
    {
        DB::connection($connection)->statement(
            'select lifecycle_stamp_actor_when_status(?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $column, json_encode($statuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Empties columns a row does not keep in a status: on every write that
     * leaves the row in one of the statuses they become NULL, also what the
     * write itself sets, and also under the maintenance override (V7.59):
     *
     *     LifecycleSchema::clearWhenStatus('user_devices', ['push_provider', 'push_token_encrypted'], ['revoked'], name: 'push');
     *
     * Calls the PostgreSQL function lifecycle_clear_when_status(), which
     * checks the table, the (nullable) columns and the statuses and creates
     * the trigger trg_<table>_clear_<name>. Calling it again with the same
     * name replaces the rule.
     *
     * @param  list<string>  $columns  at least one, nullable
     * @param  list<string>  $statuses  at least one, defined for the table
     */
    public static function clearWhenStatus(string $table, array $columns, array $statuses, string $name, ?string $connection = null): void
    {
        DB::connection($connection)->statement(
            'select lifecycle_clear_when_status(?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)), array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $name, json_encode($columns, JSON_THROW_ON_ERROR), json_encode($statuses, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Makes a "done by" column come from the request context: left empty on
     * insert it is filled with app.user_id, and a value naming anyone else
     * (or any value without a user context) is refused; clearing it on an
     * update stays possible (only the maintenance override may name another
     * user).
     *
     *     LifecycleSchema::actorFromContext('audit_logs', 'actor_user_id');
     *
     * Calls the PostgreSQL function lifecycle_actor_from_context(), which
     * checks the table and column and creates the trigger
     * trg_<table>_actor_<column>. Calling it again replaces the rule (V7.29).
     */
    public static function actorFromContext(string $table, string $column, ?string $connection = null): void
    {
        DB::connection($connection)->statement('select lifecycle_actor_from_context(?::text, ?::text)', [$table, $column]);
    }

    /**
     * Makes a write need a permission of the context user: an operation in
     * $operations is refused unless app_current_user_has_permission($code)
     * holds, for the row's building when $buildingColumn names one (or, with
     * $parentTable, for the building_id of the parent row the column points
     * to). Only the maintenance override passes without it; the table owner
     * and BYPASSRLS roles are not bound, as by row-level security.
     *
     *     LifecycleSchema::requirePermission('membership_roles', 'membership.assign_role', ['INSERT', 'UPDATE', 'DELETE']);
     *
     * A table without a building takes ANY_BUILDING instead: the permission
     * also counts from a role in any building of the context organization's
     * work (a building manager writes the organization's customers, V7.44):
     *
     *     LifecycleSchema::requirePermission('customers', 'customer.manage', ['INSERT', 'UPDATE'], LifecycleSchema::ANY_BUILDING);
     *
     * Calls the PostgreSQL function lifecycle_require_permission(), which
     * checks its arguments and creates the trigger trg_<table>_perm_<code>.
     * Calling it again replaces the rule (V7.30). With first, the rule is
     * named trg_<table>_0_perm_<code> (lifecycle_require_permission_first(),
     * V7.54) and runs before every other rule of the table, so a caller
     * without the permission always hears that first:
     *
     *     LifecycleSchema::requirePermission('meters', 'meter.manage', ['INSERT', 'UPDATE'], 'building_id', first: true);
     *
     * @param  list<'INSERT'|'UPDATE'|'DELETE'>  $operations
     */
    public static function requirePermission(
        string $table,
        string $code,
        array $operations,
        ?string $buildingColumn = null,
        ?string $parentTable = null,
        ?string $connection = null,
        bool $first = false,
    ): void {
        DB::connection($connection)->statement(
            $first
                ? 'select lifecycle_require_permission_first(?::text, ?::text, ?::text[], ?::text, ?::text)'
                : 'select lifecycle_require_permission(?::text, ?::text, ?::text[], ?::text, ?::text)',
            [$table, $code, '{'.implode(',', $operations).'}', $buildingColumn, $parentTable],
        );
    }

    /**
     * Makes a building's records written only by the people of its owner, or
     * of an organization whose grant in force has one of $accessRoles (none:
     * the owner only), whatever permissions they hold: an organization role
     * counts in every building its organization can reach. Use it next to
     * requirePermission(), and freeze the building column (freezeColumns()),
     * since the row's new building is the one checked. Only the maintenance
     * override passes; the table owner and BYPASSRLS roles are not bound.
     *
     *     LifecycleSchema::requireBuildingAccess('flats', ['INSERT', 'UPDATE'], ['building_manager']);
     *
     * Calls the PostgreSQL function lifecycle_require_building_access(), which
     * checks its arguments and creates the trigger trg_<table>_building_access.
     * Calling it again replaces the rule (V7.44).
     *
     * @param  list<'INSERT'|'UPDATE'|'DELETE'>  $operations
     * @param  list<string>  $accessRoles  access roles of building_access_grants
     */
    public static function requireBuildingAccess(
        string $table,
        array $operations,
        array $accessRoles = [],
        string $buildingColumn = 'building_id',
        ?string $parentTable = null,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_building_access(?::text, ?::text[], ?::text[], ?::text, ?::text)',
            [$table, '{'.implode(',', $operations).'}', '{'.implode(',', $accessRoles).'}', $buildingColumn, $parentTable],
        );
    }

    /**
     * Makes a write need a feature of the row's building: an operation in
     * $operations is refused unless building_has_feature() holds for the
     * building in $buildingColumn (or, with $parentTable, for the building_id
     * of the parent row the column points to), that is, unless the plan of the
     * building's running subscription has the feature enabled. Only the
     * maintenance override passes; the table owner and BYPASSRLS roles are not
     * bound, and a write made by another rule is that rule's.
     *
     *     LifecycleSchema::requireFeature('gas_supply_receipts', 'module.gas_supply', ['INSERT', 'UPDATE'], 'building_id');
     *
     * Calls the PostgreSQL function lifecycle_require_feature(), which checks
     * its arguments and creates the trigger trg_<table>_feature_<code>.
     * Calling it again replaces the rule (V7.37).
     *
     * @param  list<'INSERT'|'UPDATE'|'DELETE'>  $operations
     */
    public static function requireFeature(
        string $table,
        string $feature,
        array $operations,
        string $buildingColumn = 'building_id',
        ?string $parentTable = null,
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_require_feature(?::text, ?::text, ?::text[], ?::text, ?::text)',
            [$table, $feature, '{'.implode(',', $operations).'}', $buildingColumn, $parentTable],
        );
    }

    /**
     * Makes a row change only by its own user: an operation in $operations
     * is refused unless $userColumn names the context user (app.user_id),
     * before and after the change. Only the maintenance override passes; the
     * table owner and BYPASSRLS roles are not bound, as by row-level security.
     *
     *     LifecycleSchema::ownRowOnly('users', 'id', ['UPDATE', 'DELETE']);
     *
     * Calls the PostgreSQL function lifecycle_own_row_only(), which checks its
     * arguments and creates the trigger trg_<table>_own_row. Calling it again
     * replaces the rule (V7.32).
     *
     * @param  list<'UPDATE'|'DELETE'>  $operations
     */
    public static function ownRowOnly(string $table, string $userColumn, array $operations, ?string $connection = null): void
    {
        DB::connection($connection)->statement(
            'select lifecycle_own_row_only(?::text, ?::text, ?::text[])',
            [$table, $userColumn, '{'.implode(',', $operations).'}'],
        );
    }

    /**
     * Makes a status step the own step of the row's user: only the user
     * $userColumn names (app.user_id, the same before and after) moves a row
     * from $from to $to, the step changes only the status and $columns, the
     * table's permission rules do not apply to it (it is that user's own
     * consent), and nobody inserts a row already in $to. Only the
     * maintenance override passes; the table owner and BYPASSRLS roles are
     * not bound, as by row-level security. The transition must exist in
     * status_transitions, where the step is recorded.
     *
     *     LifecycleSchema::ownTransition('organization_memberships', 'user_id', from: 'invited', to: 'active', columns: ['joined_at']);
     *
     * Calls the PostgreSQL function lifecycle_own_transition(), which checks
     * its arguments and creates the trigger trg_<table>_own_transition.
     * Calling it again replaces the step (V7.32).
     *
     * @param  list<string>  $columns
     */
    public static function ownTransition(
        string $table,
        string $userColumn,
        string $from,
        string $to,
        array $columns = [],
        ?string $connection = null,
    ): void {
        DB::connection($connection)->statement(
            'select lifecycle_own_transition(?::text, ?::text, ?::text, ?::text, array(select jsonb_array_elements_text(?::jsonb)))',
            [$table, $userColumn, $from, $to, json_encode($columns, JSON_THROW_ON_ERROR)],
        );
    }
}
