<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a building may use follows its subscription (owner decision D73-3,
 * design V7.37): one source for the database rules, the app's feature:
 * middleware and the /me payload.
 *
 * - building_features(building): the enabled features (with their limit) of
 *   the plan version of the building's running subscription that has
 *   started, leaving out a feature switched off in the catalogue. Running is
 *   what the status catalogue marks active (trial, active, past_due, grace),
 *   so a late payment does not stop the building. Integrity lookup: it reads
 *   the subscription the grantee cannot see, and answers only an
 *   organization with access to the building, or the platform.
 * - building_has_feature(building, feature): one code.
 * - Generic rule lifecycle_require_feature(table, feature, operations,
 *   building column[, parent table]) (LifecycleSchema::requireFeature()):
 *   a write of the named operations is refused unless the row's building
 *   (or its parent row's building) has the feature. Only the maintenance
 *   override passes; the table owner and BYPASSRLS roles are not bound, and
 *   a write made by another rule is that rule's, as with requirePermission().
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION building_features(p_building_id BIGINT)
            RETURNS TABLE (feature_code TEXT, limit_value BIGINT) LANGUAGE sql STABLE AS $$
              SELECT pf.feature_code::TEXT, pf.limit_value
                FROM building_subscriptions bs
                JOIN plan_features pf
                  ON pf.plan_version_id = bs.plan_version_id AND pf.enabled AND pf.is_active AND NOT pf.is_deleted
                JOIN feature_catalog fc
                  ON fc.feature_code = pf.feature_code AND fc.is_active AND NOT fc.is_deleted
               WHERE bs.building_id = p_building_id
                 AND bs.is_active AND NOT bs.is_deleted
                 -- clock_timestamp(): a subscription written earlier in the same transaction counts.
                 AND bs.starts_at <= clock_timestamp()
                 AND (organization_can_access_building(app_current_organization_id(), p_building_id)
                      OR 'platform.subscription.view' IN (SELECT app_current_user_permissions(NULL)))
            $$;
            REVOKE EXECUTE ON FUNCTION building_features(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION building_features(BIGINT) TO gasflow_app;
            SELECT adopt_integrity_lookup('building_features(bigint)');

            CREATE OR REPLACE FUNCTION building_has_feature(p_building_id BIGINT, p_feature_code TEXT)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (SELECT 1 FROM building_features(p_building_id) f WHERE f.feature_code = p_feature_code)
            $$;

            CREATE OR REPLACE FUNCTION lifecycle_guard_feature() RETURNS TRIGGER
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
              feature TEXT := TG_ARGV[0];
              building_column TEXT := TG_ARGV[1];
              parent_table TEXT := NULLIF(TG_ARGV[2], '');
              target JSONB := to_jsonb(CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END);
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              building BIGINT;
            BEGIN
              IF caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                 OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller)
                 OR pg_trigger_depth() > 1
                 OR lifecycle_override_active() THEN
                RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
              END IF;
              building := (target ->> building_column)::BIGINT;
              IF parent_table IS NOT NULL THEN
                EXECUTE format('SELECT building_id FROM %I WHERE id = $1', parent_table) INTO building USING building;
              END IF;
              IF building IS NOT NULL AND NOT EXISTS (SELECT 1 FROM building_features(building) f WHERE f.feature_code = feature) THEN
                RAISE EXCEPTION '% %: building % has no % in its subscription', TG_TABLE_NAME,
                  CASE WHEN TG_OP = 'INSERT' THEN 'new row' ELSE COALESCE(target ->> 'id', 'row') END, building, feature
                  USING ERRCODE = 'insufficient_privilege',
                        HINT = 'Subscribe the building to a plan with this feature, or switch the feature on in its plan.';
              END IF;
              RETURN CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END;
            END; $$;
            SELECT adopt_integrity_check('lifecycle_guard_feature()');

            CREATE OR REPLACE FUNCTION lifecycle_require_feature(p_table TEXT, p_feature TEXT, p_operations TEXT[],
                                                                 p_building_column TEXT, p_parent_table TEXT DEFAULT NULL)
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              trigger_name TEXT := 'trg_' || p_table || '_feature_' || replace(p_feature, '.', '_');
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM feature_catalog WHERE feature_code = p_feature AND NOT is_deleted) THEN
                RAISE EXCEPTION 'Feature % is not in the catalogue', p_feature;
              END IF;
              IF cardinality(p_operations) = 0
                 OR EXISTS (SELECT 1 FROM unnest(p_operations) op WHERE op NOT IN ('INSERT', 'UPDATE', 'DELETE')) THEN
                RAISE EXCEPTION 'Operations must be INSERT, UPDATE or DELETE: %', p_operations;
              END IF;
              IF NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_table
                      AND column_name = p_building_column AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Table % has no BIGINT column %', p_table, p_building_column;
              END IF;
              IF p_parent_table IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM information_schema.columns
                    WHERE table_schema = current_schema() AND table_name = p_parent_table
                      AND column_name = 'building_id' AND data_type = 'bigint') THEN
                RAISE EXCEPTION 'Parent table % needs a building_id column', p_parent_table;
              END IF;
              IF length(trigger_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name % is longer than 63 characters', trigger_name;
              END IF;
              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE %s ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_feature(%L, %L, %L)',
                trigger_name, array_to_string(p_operations, ' OR '), p_table,
                p_feature, p_building_column, COALESCE(p_parent_table, '')
              );
            END; $$;
            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_require_feature(TEXT, TEXT, TEXT[], TEXT, TEXT) FROM PUBLIC, gasflow_app, gasflow_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS lifecycle_require_feature(TEXT, TEXT, TEXT[], TEXT, TEXT);
            DROP FUNCTION IF EXISTS lifecycle_guard_feature();
            DROP FUNCTION IF EXISTS building_has_feature(BIGINT, TEXT);
            DROP FUNCTION IF EXISTS building_features(BIGINT);
            SQL);
    }
};
