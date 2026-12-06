<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A building subscription follows its plan version and its own state machine
 * (owner decision D73-3, design V7.37). Measured before: two running
 * subscriptions for one building, a subscription to a draft version or
 * starting before the version, cancelled -> active, a subscription moved to
 * another building or another plan.
 *
 * - Enforced transitions (platform.subscription.manage): trial -> active,
 *   cancelled, expired; active -> past_due, cancelled, expired; past_due ->
 *   active, grace, cancelled, expired; grace -> active, cancelled, expired.
 *   Cancelled and expired are final.
 * - One running subscription per building: running is what the status
 *   catalogue marks active (trial, active, past_due, grace), so the unique
 *   index reads is_active, not a list of codes.
 * - Building, plan version and start are fixed once written: a plan change is
 *   a new subscription after the old one is cancelled.
 * - A new subscription takes an offered (active) plan version and starts
 *   inside the version's dates, on the building's own calendar.
 * - An ended subscription keeps its dates as they ended.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'building_subscriptions';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('building_subscriptions', 'trial',    'active',    'platform.subscription.manage'),
              ('building_subscriptions', 'trial',    'cancelled', 'platform.subscription.manage'),
              ('building_subscriptions', 'trial',    'expired',   'platform.subscription.manage'),
              ('building_subscriptions', 'active',   'past_due',  'platform.subscription.manage'),
              ('building_subscriptions', 'active',   'cancelled', 'platform.subscription.manage'),
              ('building_subscriptions', 'active',   'expired',   'platform.subscription.manage'),
              ('building_subscriptions', 'past_due', 'active',    'platform.subscription.manage'),
              ('building_subscriptions', 'past_due', 'grace',     'platform.subscription.manage'),
              ('building_subscriptions', 'past_due', 'cancelled', 'platform.subscription.manage'),
              ('building_subscriptions', 'past_due', 'expired',   'platform.subscription.manage'),
              ('building_subscriptions', 'grace',    'active',    'platform.subscription.manage'),
              ('building_subscriptions', 'grace',    'cancelled', 'platform.subscription.manage'),
              ('building_subscriptions', 'grace',    'expired',   'platform.subscription.manage');

            CREATE UNIQUE INDEX ux_building_subscriptions_one_running
              ON building_subscriptions (building_id) WHERE is_active AND NOT is_deleted;

            CREATE OR REPLACE FUNCTION validate_building_subscription_start() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              v RECORD;
              start_day DATE;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT pv.effective_from, pv.effective_to, pv.version_no, p.code AS plan_code
                INTO v
                FROM plan_versions pv JOIN saas_plans p ON p.id = pv.saas_plan_id
               WHERE pv.id = NEW.plan_version_id;
              SELECT (NEW.starts_at AT TIME ZONE b.timezone)::date INTO start_day FROM buildings b WHERE b.id = NEW.building_id;
              -- A missing version or building is reported by its foreign key.
              IF v.effective_from IS NOT NULL AND start_day IS NOT NULL
                 AND (start_day < v.effective_from OR (v.effective_to IS NOT NULL AND start_day > v.effective_to)) THEN
                RAISE EXCEPTION 'A subscription to % version % starts on % (building calendar), outside the version''s dates % to %',
                  v.plan_code, v.version_no, start_day, v.effective_from, COALESCE(v.effective_to::TEXT, 'open')
                  USING HINT = 'Start it inside the version''s dates, or take the version offered on that day.';
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_building_subscriptions_start
            BEFORE INSERT ON building_subscriptions
            FOR EACH ROW EXECUTE FUNCTION validate_building_subscription_start();
            SELECT adopt_integrity_check('validate_building_subscription_start()');
            SQL);

        LifecycleSchema::freezeColumns('building_subscriptions',
            ['building_id', 'plan_version_id', 'starts_at'], editableStatuses: [], name: 'terms');
        LifecycleSchema::freezeColumns('building_subscriptions',
            ['current_period_start', 'current_period_end', 'trial_ends_at', 'grace_ends_at', 'cancel_at_period_end', 'cancelled_at', 'ended_at'],
            editableStatuses: ['trial', 'active', 'past_due', 'grace'], name: 'dates');
        LifecycleSchema::refuseNewChildrenWhenParentClosed('building_subscriptions', parent: 'plan_versions',
            foreignKey: 'plan_version_id', closedStatuses: ['draft', 'retired']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_subscriptions_closed_parent_insert ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_freeze_dates ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_freeze_terms ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_start ON building_subscriptions;
            DROP FUNCTION IF EXISTS validate_building_subscription_start();
            DROP INDEX IF EXISTS ux_building_subscriptions_one_running;
            DELETE FROM status_transitions WHERE entity_name = 'building_subscriptions';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'building_subscriptions';
            SQL);
    }
};
