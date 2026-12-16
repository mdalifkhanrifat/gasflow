<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A cancelled occupancy no longer keeps its flat and customer (design V7.51,
 * Phase 6G). Measured in the browser: after an occupancy without a last day
 * was cancelled, neither its flat nor its customer could ever be deleted,
 * because the V7.47 rule counted children of every status.
 *
 * - lifecycle_refuse_hiding_with_current_children_in_status(): as
 *   lifecycle_refuse_hiding_with_current_children() (whose arguments stay
 *   as they are), and only children in the given statuses block.
 * - Flats and customers: active and ended occupancies block, cancelled ones
 *   do not. The trigger keeps its name, so the call replaces the V7.47 rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_refuse_hiding_with_current_children_in_status(
              p_parent TEXT, p_name TEXT, p_child TEXT, p_column TEXT, p_until_column TEXT, p_child_statuses TEXT[]
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_parent || '_hide_' || p_name;
            BEGIN
              IF COALESCE(cardinality(p_child_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one status of % that keeps % (or use lifecycle_refuse_hiding_with_current_children)', p_child, p_parent;
              END IF;
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_column, p_child_statuses, '{}', p_name);
              PERFORM lifecycle_assert_status_link(p_child, p_parent, p_until_column, '{}', '{}', p_name);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_child);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE UPDATE OF is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_hiding_with_children(%L, %L, %L, %L)',
                trigger_name, p_parent, p_child, p_column, array_to_string(p_child_statuses, ','), p_until_column
              );
            END; $$;

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_refuse_hiding_with_current_children_in_status(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);

        foreach (['flats' => 'flat_id', 'customers' => 'customer_id'] as $parent => $foreignKey) {
            LifecycleSchema::refuseHidingWithCurrentChildren($parent, child: 'flat_occupancies', foreignKey: $foreignKey,
                untilColumn: 'valid_to', childStatuses: ['active', 'ended']);
        }
    }

    /**
     * Back to the V7.47 rule: occupancies of every status keep their flat and customer.
     */
    public function down(): void
    {
        foreach (['flats' => 'flat_id', 'customers' => 'customer_id'] as $parent => $foreignKey) {
            LifecycleSchema::refuseHidingWithCurrentChildren($parent, child: 'flat_occupancies', foreignKey: $foreignKey, untilColumn: 'valid_to');
        }

        DB::unprepared('DROP FUNCTION IF EXISTS lifecycle_refuse_hiding_with_current_children_in_status(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[])');
    }
};
