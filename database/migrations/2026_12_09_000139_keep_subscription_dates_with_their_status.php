<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A subscription's dates agree with its status (owner decision D75-1, design
 * V7.40). Measured before (5D-0, P1): a trial without an end or ending before
 * it started, a trial on a version without trial days, a running
 * subscription without a period, a grace end outside grace, a cancelled one
 * without its cancel or end time, a monthly period of 400 days, a period
 * extended by ten years.
 *
 * - CHECK building_subscription_dates_match_status(): a trial has its end
 *   after the start; active, past_due and grace have a current period; a
 *   grace end only in grace (kept once ended); running ones have no cancel or
 *   end time; cancelled has both, expired has its end only.
 * - cancelled_at (cancelled) and ended_at (cancelled, expired) are stamped by
 *   the database (generic stampWhenStatus()) and written once.
 * - validate_building_subscription_terms() (integrity check): a trial only on
 *   a version with trial days, ending at most that many days after the start;
 *   a period starts no earlier than the subscription and lasts exactly the
 *   version's interval (one month or one year) on the building's calendar. A
 *   free extension is a credit (Phase 5E), never a date edit.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION building_subscription_dates_match_status(
              p_status TEXT, p_starts_at TIMESTAMPTZ, p_trial_ends_at TIMESTAMPTZ,
              p_period_start TIMESTAMPTZ, p_period_end TIMESTAMPTZ, p_grace_ends_at TIMESTAMPTZ,
              p_cancelled_at TIMESTAMPTZ, p_ended_at TIMESTAMPTZ)
            RETURNS BOOLEAN LANGUAGE sql IMMUTABLE AS $$
              SELECT CASE p_status
                WHEN 'trial' THEN p_trial_ends_at IS NOT NULL AND p_trial_ends_at > p_starts_at
                                  AND p_grace_ends_at IS NULL AND p_cancelled_at IS NULL AND p_ended_at IS NULL
                WHEN 'active' THEN p_period_start IS NOT NULL AND p_period_end IS NOT NULL
                                  AND p_grace_ends_at IS NULL AND p_cancelled_at IS NULL AND p_ended_at IS NULL
                WHEN 'past_due' THEN p_period_start IS NOT NULL AND p_period_end IS NOT NULL
                                  AND p_grace_ends_at IS NULL AND p_cancelled_at IS NULL AND p_ended_at IS NULL
                WHEN 'grace' THEN p_period_start IS NOT NULL AND p_period_end IS NOT NULL
                                  AND p_grace_ends_at IS NOT NULL AND p_cancelled_at IS NULL AND p_ended_at IS NULL
                WHEN 'cancelled' THEN p_cancelled_at IS NOT NULL AND p_ended_at IS NOT NULL
                WHEN 'expired' THEN p_cancelled_at IS NULL AND p_ended_at IS NOT NULL
                ELSE TRUE
              END
            $$;

            ALTER TABLE building_subscriptions
              ADD CONSTRAINT ck_building_subscriptions_dates_match_status CHECK (
                building_subscription_dates_match_status(status, starts_at, trial_ends_at, current_period_start,
                  current_period_end, grace_ends_at, cancelled_at, ended_at));

            CREATE OR REPLACE FUNCTION validate_building_subscription_terms() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              v RECORD;
              tz TEXT;
              span INTERVAL;
              expected TIMESTAMPTZ;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT pv.trial_days, pv.billing_interval, pv.version_no, p.code AS plan_code
                INTO v
                FROM plan_versions pv JOIN saas_plans p ON p.id = pv.saas_plan_id
               WHERE pv.id = NEW.plan_version_id;
              SELECT b.timezone INTO tz FROM buildings b WHERE b.id = NEW.building_id;
              -- A missing version or building is reported by its foreign key.
              IF v.plan_code IS NULL OR tz IS NULL THEN
                RETURN NEW;
              END IF;

              IF NEW.status = 'trial' AND NEW.trial_ends_at IS NOT NULL
                 AND (TG_OP = 'INSERT' OR NEW.trial_ends_at IS DISTINCT FROM OLD.trial_ends_at OR NEW.status IS DISTINCT FROM OLD.status) THEN
                IF v.trial_days = 0 THEN
                  RAISE EXCEPTION '% version % has no trial days: the subscription cannot start as a trial', v.plan_code, v.version_no
                    USING HINT = 'Start it active, or take a version with trial days.';
                END IF;
                IF NEW.trial_ends_at > ((NEW.starts_at AT TIME ZONE tz) + make_interval(days => v.trial_days)) AT TIME ZONE tz THEN
                  RAISE EXCEPTION 'The trial ends after the % trial days of % version %', v.trial_days, v.plan_code, v.version_no
                    USING HINT = 'End the trial within the version''s trial days.';
                END IF;
              END IF;

              IF NEW.current_period_start IS NOT NULL AND NEW.current_period_end IS NOT NULL
                 AND (TG_OP = 'INSERT' OR NEW.current_period_start IS DISTINCT FROM OLD.current_period_start
                      OR NEW.current_period_end IS DISTINCT FROM OLD.current_period_end) THEN
                IF NEW.current_period_start < NEW.starts_at THEN
                  RAISE EXCEPTION 'The current period starts before the subscription (%)', NEW.starts_at
                    USING HINT = 'Start the period on or after the subscription''s start.';
                END IF;
                span := CASE v.billing_interval WHEN 'yearly' THEN INTERVAL '1 year' ELSE INTERVAL '1 month' END;
                expected := ((NEW.current_period_start AT TIME ZONE tz) + span) AT TIME ZONE tz;
                IF NEW.current_period_end <> expected THEN
                  RAISE EXCEPTION 'A % period of % version % starting % ends at %, not %', v.billing_interval, v.plan_code, v.version_no,
                    NEW.current_period_start, expected, NEW.current_period_end
                    USING HINT = 'A period lasts the plan''s interval; give free time as a credit, not a longer period.';
                END IF;
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_building_subscriptions_terms_match
            BEFORE INSERT OR UPDATE OF status, trial_ends_at, current_period_start, current_period_end ON building_subscriptions
            FOR EACH ROW EXECUTE FUNCTION validate_building_subscription_terms();
            SELECT adopt_integrity_check('validate_building_subscription_terms()');
            SQL);

        LifecycleSchema::stampWhenStatus('building_subscriptions', 'cancelled_at', ['cancelled']);
        LifecycleSchema::stampWhenStatus('building_subscriptions', 'ended_at', ['cancelled', 'expired']);
        LifecycleSchema::writeOnce('building_subscriptions', ['cancelled_at', 'ended_at'], name: 'ended');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_subscriptions_write_once_ended ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_stamp_ended_at ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_stamp_cancelled_at ON building_subscriptions;
            DROP TRIGGER IF EXISTS trg_building_subscriptions_terms_match ON building_subscriptions;
            DROP FUNCTION IF EXISTS validate_building_subscription_terms();
            ALTER TABLE building_subscriptions DROP CONSTRAINT IF EXISTS ck_building_subscriptions_dates_match_status;
            DROP FUNCTION IF EXISTS building_subscription_dates_match_status(TEXT, TIMESTAMPTZ, TIMESTAMPTZ, TIMESTAMPTZ, TIMESTAMPTZ, TIMESTAMPTZ, TIMESTAMPTZ, TIMESTAMPTZ);
            SQL);
    }
};
