<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a plan version sells is fixed once it is offered (owner decision
 * D73-2, design V7.36). Measured before: the price and start of an active,
 * subscribed version changed; features were added to a sold and to a retired
 * version; a retired version came back; a limit was set on a feature that
 * has none; a version was active without any feature.
 *
 * - Plans and versions follow enforced transitions draft -> active ->
 *   retired (platform.catalogue.manage). A plan retires once none of its
 *   versions is still offered; a retired plan gets no new version, and a
 *   version is offered only while its plan is.
 * - A version's terms (plan, number, interval, price, currency, start, trial
 *   days) are frozen after draft; its end may still be set while it is
 *   offered, so the next version can follow it. A price change is a new
 *   version.
 * - A version is offered only with at least one enabled feature (generic
 *   requireChildren()), and its features are written only while it is a
 *   draft (no new ones, no changes once active or retired).
 * - A limit belongs to a limitable feature and is not negative.
 * - Versions that were hidden (an abandoned draft) no longer block the dates
 *   of the plan's other versions.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name IN ('saas_plans', 'plan_versions');
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('saas_plans',    'draft',  'active',  'platform.catalogue.manage'),
              ('saas_plans',    'active', 'retired', 'platform.catalogue.manage'),
              ('plan_versions', 'draft',  'active',  'platform.catalogue.manage'),
              ('plan_versions', 'active', 'retired', 'platform.catalogue.manage');

            ALTER TABLE plan_versions
              DROP CONSTRAINT ex_plan_version_period_no_overlap,
              ADD CONSTRAINT ex_plan_version_period_no_overlap
                EXCLUDE USING gist (
                  saas_plan_id WITH =,
                  billing_interval WITH =,
                  daterange(effective_from, CASE WHEN effective_to IS NULL THEN NULL ELSE effective_to + 1 END, '[)') WITH &&
                ) WHERE (NOT is_deleted);

            ALTER TABLE plan_features
              ADD CONSTRAINT ck_plan_features_limit_value CHECK (limit_value IS NULL OR limit_value >= 0);

            CREATE OR REPLACE FUNCTION validate_plan_feature_limit() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.limit_value IS NOT NULL
                 AND NOT (SELECT is_limitable FROM feature_catalog WHERE feature_code = NEW.feature_code) THEN
                RAISE EXCEPTION 'Feature % has no limit; leave limit_value empty', NEW.feature_code;
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_plan_features_limit
            BEFORE INSERT OR UPDATE OF feature_code, limit_value ON plan_features
            FOR EACH ROW EXECUTE FUNCTION validate_plan_feature_limit();
            SELECT adopt_integrity_check('validate_plan_feature_limit()');
            SQL);

        LifecycleSchema::requireChildrenStatus('saas_plans', child: 'plan_versions',
            foreignKey: 'saas_plan_id', whenStatuses: ['retired'], childStatuses: ['draft', 'retired']);
        LifecycleSchema::refuseNewChildrenWhenParentClosed('plan_versions', parent: 'saas_plans',
            foreignKey: 'saas_plan_id', closedStatuses: ['retired']);
        LifecycleSchema::requireParentStatus('plan_versions', parent: 'saas_plans',
            foreignKey: 'saas_plan_id', parentStatuses: ['active'], whenStatuses: ['active']);

        LifecycleSchema::freezeColumns('plan_versions',
            ['saas_plan_id', 'version_no', 'billing_interval', 'price', 'currency', 'effective_from', 'trial_days'],
            editableStatuses: ['draft'], name: 'terms');
        LifecycleSchema::freezeColumns('plan_versions', ['effective_to'], editableStatuses: ['draft', 'active'], name: 'end');
        LifecycleSchema::requireChildren('plan_versions', child: 'plan_features',
            foreignKey: 'plan_version_id', whenStatuses: ['active'], childFlag: 'enabled', name: 'features');

        // Covers new features too (BEFORE INSERT OR UPDATE).
        LifecycleSchema::freezeWhenParentClosed('plan_features', parent: 'plan_versions',
            foreignKey: 'plan_version_id', closedStatuses: ['active', 'retired']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_plan_features_closed_parent ON plan_features;
            DROP TRIGGER IF EXISTS trg_plan_versions_needs_features ON plan_versions;
            DROP TRIGGER IF EXISTS trg_plan_versions_freeze_end ON plan_versions;
            DROP TRIGGER IF EXISTS trg_plan_versions_freeze_terms ON plan_versions;
            DROP TRIGGER IF EXISTS trg_plan_versions_parent_saas_plans ON plan_versions;
            DROP TRIGGER IF EXISTS trg_plan_versions_closed_parent_insert ON plan_versions;
            DROP TRIGGER IF EXISTS trg_saas_plans_children_plan_versions ON saas_plans;

            DROP TRIGGER IF EXISTS trg_plan_features_limit ON plan_features;
            DROP FUNCTION IF EXISTS validate_plan_feature_limit();
            ALTER TABLE plan_features DROP CONSTRAINT IF EXISTS ck_plan_features_limit_value;

            ALTER TABLE plan_versions
              DROP CONSTRAINT ex_plan_version_period_no_overlap,
              ADD CONSTRAINT ex_plan_version_period_no_overlap
                EXCLUDE USING gist (
                  saas_plan_id WITH =,
                  billing_interval WITH =,
                  daterange(effective_from, CASE WHEN effective_to IS NULL THEN NULL ELSE effective_to + 1 END, '[)') WITH &&
                );

            DELETE FROM status_transitions WHERE entity_name IN ('saas_plans', 'plan_versions');
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name IN ('saas_plans', 'plan_versions');
            SQL);
    }
};
