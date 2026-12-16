<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Building ownership and gas vendor history (design V7.48). Measured before:
 * a building owner organization became the gas vendor, an ended vendor
 * assignment was reopened and its dates rewritten, two owners held 80% each
 * at the same time, and a deleted building got new owners and vendors.
 *
 * - LifecycleSchema::requireParentKind(): the parent row has one of the
 *   given values in a column (the vendor is a gas_vendor organization).
 * - LifecycleSchema::limitTotalOverTime(): the rows of a group that are in
 *   force on the same day add up to at most a ceiling (100% of a building).
 * - A vendor assignment goes from active to ended or cancelled only; its
 *   vendor and type never change, its dates and agreement only while active.
 * - Neither gets a row under a deleted building (V7.47 rule).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_parent_kind() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              parent_table TEXT := TG_ARGV[0];
              fk_column TEXT := TG_ARGV[1];
              kind_column TEXT := TG_ARGV[2];
              kinds TEXT[] := string_to_array(TG_ARGV[3], ',');
              parent_id BIGINT := (to_jsonb(NEW) ->> fk_column)::BIGINT;
              parent_kind TEXT;
            BEGIN
              IF lifecycle_override_active() OR parent_id IS NULL THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'UPDATE' AND (to_jsonb(OLD) ->> fk_column) IS NOT DISTINCT FROM (to_jsonb(NEW) ->> fk_column) THEN
                RETURN NEW;
              END IF;
              EXECUTE format('SELECT %I::text FROM %I WHERE id = $1 FOR SHARE', kind_column, parent_table)
                INTO parent_kind USING parent_id;
              -- A missing parent is reported by its foreign key.
              IF parent_kind IS NOT NULL AND NOT parent_kind = ANY (kinds) THEN
                RAISE EXCEPTION '% % is %: %.% needs % %', parent_table, parent_id, parent_kind, TG_TABLE_NAME, fk_column,
                  kind_column, array_to_string(kinds, ' or ')
                  USING HINT = 'Choose another one (or correct it through the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_parent_kind()');

            CREATE OR REPLACE FUNCTION lifecycle_require_parent_kind(
              p_table TEXT, p_name TEXT, p_parent TEXT, p_column TEXT, p_kind_column TEXT, p_kinds TEXT[]
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE trigger_name TEXT := 'trg_' || p_table || '_kind_' || p_name;
            BEGIN
              IF COALESCE(cardinality(p_kinds), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one % of % that % needs', p_kind_column, p_parent, p_table;
              END IF;
              PERFORM lifecycle_assert_status_link(p_table, p_parent, p_column, '{}', '{}', p_name);
              PERFORM lifecycle_assert_status_link(p_parent, p_parent, p_kind_column, '{}', '{}', p_name);
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              PERFORM lifecycle_allow_integrity_lock(p_parent);
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_parent_kind(%L, %L, %L, %L)',
                trigger_name, p_column, p_table, p_parent, p_column, p_kind_column, array_to_string(p_kinds, ',')
              );
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_guard_total_over_time() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              group_column TEXT := TG_ARGV[0];
              amount_column TEXT := TG_ARGV[1];
              from_column TEXT := TG_ARGV[2];
              until_column TEXT := TG_ARGV[3];
              ceiling NUMERIC := TG_ARGV[4]::NUMERIC;
              new_row JSONB := to_jsonb(NEW);
              group_id TEXT := new_row ->> group_column;
              amount NUMERIC := (new_row ->> amount_column)::NUMERIC;
              starts DATE := (new_row ->> from_column)::DATE;
              ends DATE := (new_row ->> until_column)::DATE;
              peak_day DATE;
              peak NUMERIC;
            BEGIN
              IF lifecycle_override_active() OR NEW.is_deleted OR amount IS NULL OR group_id IS NULL THEN
                RETURN NEW;
              END IF;
              -- One writer per group at a time: two rows written together cannot both pass.
              PERFORM pg_advisory_xact_lock(hashtextextended(TG_TABLE_NAME || ':' || group_id, 0));
              -- The total is highest on a day one of the rows starts.
              EXECUTE format($q$
                WITH others AS (
                  SELECT %I AS starts, %I AS ends, %I AS amount FROM %I
                   WHERE %I::text = $1 AND id IS DISTINCT FROM $2 AND NOT is_deleted
                     AND %I <= COALESCE($4, 'infinity') AND (%I IS NULL OR %I >= $3))
                SELECT d, $5 + COALESCE((SELECT sum(o.amount) FROM others o WHERE o.starts <= d AND (o.ends IS NULL OR o.ends >= d)), 0)
                  FROM (SELECT $3 AS d UNION SELECT starts FROM others WHERE amount IS NOT NULL AND starts > $3) points
                 ORDER BY 2 DESC, 1 LIMIT 1$q$,
                from_column, until_column, amount_column, TG_TABLE_NAME, group_column, from_column, until_column, until_column)
                INTO peak_day, peak USING group_id, NEW.id, starts, ends, amount;
              IF peak > ceiling THEN
                RAISE EXCEPTION '%: % adds up to % on % for % %, more than %', TG_TABLE_NAME, amount_column,
                  peak, peak_day, group_column, group_id, ceiling
                  USING HINT = 'End or lower the other rows first (or use the maintenance override).';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_total_over_time()');

            CREATE OR REPLACE FUNCTION lifecycle_limit_total_over_time(
              p_table TEXT, p_name TEXT, p_group_column TEXT, p_amount_column TEXT, p_from_column TEXT, p_until_column TEXT, p_ceiling NUMERIC
            ) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_total_' || p_name;
              c TEXT;
            BEGIN
              IF p_ceiling IS NULL THEN
                RAISE EXCEPTION 'Name the most that % of % may add up to', p_amount_column, p_table;
              END IF;
              FOREACH c IN ARRAY ARRAY[p_group_column, p_amount_column, p_from_column, p_until_column] LOOP
                PERFORM lifecycle_assert_status_link(p_table, p_table, c, '{}', '{}', p_name);
              END LOOP;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE OF %I, %I, %I, %I, is_deleted, deleted_at ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_total_over_time(%L, %L, %L, %L, %L)',
                trigger_name, p_group_column, p_amount_column, p_from_column, p_until_column, p_table,
                p_group_column, p_amount_column, p_from_column, p_until_column, p_ceiling
              );
            END; $$;

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_parent_kind(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            REVOKE EXECUTE ON FUNCTION lifecycle_limit_total_over_time(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, NUMERIC) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'building_vendor_assignments';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('building_vendor_assignments', 'active', 'ended',     'ownership.manage'),
              ('building_vendor_assignments', 'active', 'cancelled', 'ownership.manage');
            SQL);

        LifecycleSchema::requireParentKind('building_vendor_assignments', parent: 'organizations',
            foreignKey: 'vendor_organization_id', column: 'organization_type', kinds: ['gas_vendor'], name: 'vendor');
        LifecycleSchema::freezeColumns('building_vendor_assignments', ['vendor_organization_id', 'assignment_type'], editableStatuses: [], name: 'vendor');
        LifecycleSchema::freezeColumns('building_vendor_assignments', ['agreement_reference', 'valid_from', 'valid_to'], editableStatuses: ['active'], name: 'closed');
        LifecycleSchema::refuseChildrenOfHiddenParent('building_vendor_assignments', parent: 'buildings', foreignKey: 'building_id');
        LifecycleSchema::limitTotalOverTime('building_ownerships', group: 'building_id', amount: 'ownership_share',
            from: 'valid_from', until: 'valid_to', ceiling: 100, name: 'share');
        LifecycleSchema::refuseChildrenOfHiddenParent('building_ownerships', parent: 'buildings', foreignKey: 'building_id');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_kind_vendor ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_freeze_vendor ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_freeze_closed ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_hidden_parent ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_building_ownerships_total_share ON building_ownerships;
            DROP TRIGGER IF EXISTS trg_building_ownerships_hidden_parent ON building_ownerships;
            DELETE FROM status_transitions WHERE entity_name = 'building_vendor_assignments';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'building_vendor_assignments';
            DROP FUNCTION IF EXISTS lifecycle_require_parent_kind(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_limit_total_over_time(TEXT, TEXT, TEXT, TEXT, TEXT, TEXT, NUMERIC);
            DROP FUNCTION IF EXISTS lifecycle_guard_parent_kind();
            DROP FUNCTION IF EXISTS lifecycle_guard_total_over_time();
            SQL);
    }
};
