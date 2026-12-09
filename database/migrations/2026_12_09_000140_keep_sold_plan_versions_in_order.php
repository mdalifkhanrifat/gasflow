<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plan versions stay in order and keep their subscribers inside their dates
 * (owner decisions D75-4 and D75-5, design V7.40). Measured before (5D-0,
 * P4): a version numbered below an earlier one (5, then 3), and a sold
 * version's end moved before one of its subscribers started.
 *
 * - A new version is numbered above every version of its plan with the same
 *   billing interval (hidden ones included; a monthly and a yearly version
 *   may share a number), and its number never changes afterwards.
 * - A version's end (effective_to) is never before the day, on the
 *   building's calendar, any of its subscriptions starts. Retiring a version
 *   with running subscribers stays allowed: they keep their price.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION validate_plan_version_number() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              highest INTEGER;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT max(pv.version_no) INTO highest
                FROM plan_versions pv
               WHERE pv.saas_plan_id = NEW.saas_plan_id AND pv.billing_interval = NEW.billing_interval;
              IF highest IS NOT NULL AND NEW.version_no <= highest THEN
                RAISE EXCEPTION 'A new % version of plan % is numbered %, not above its latest version %',
                  NEW.billing_interval, NEW.saas_plan_id, NEW.version_no, highest
                  USING HINT = 'Number it ' || (highest + 1) || '.';
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_plan_versions_number
            BEFORE INSERT ON plan_versions
            FOR EACH ROW EXECUTE FUNCTION validate_plan_version_number();
            SELECT adopt_integrity_check('validate_plan_version_number()');

            CREATE OR REPLACE FUNCTION validate_plan_version_end_after_subscribers() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              latest DATE;
            BEGIN
              IF lifecycle_override_active() OR NEW.effective_to IS NULL
                 OR NEW.effective_to IS NOT DISTINCT FROM OLD.effective_to THEN
                RETURN NEW;
              END IF;
              SELECT max((bs.starts_at AT TIME ZONE b.timezone)::date) INTO latest
                FROM building_subscriptions bs JOIN buildings b ON b.id = bs.building_id
               WHERE bs.plan_version_id = NEW.id AND NOT bs.is_deleted;
              IF latest IS NOT NULL AND NEW.effective_to < latest THEN
                RAISE EXCEPTION 'Plan version % cannot end on %: a subscription to it starts on % (building calendar)',
                  NEW.id, NEW.effective_to, latest
                  USING HINT = 'End it on or after ' || latest || ', or retire it: its subscribers keep their price.';
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_plan_versions_end_after_subscribers
            BEFORE UPDATE OF effective_to ON plan_versions
            FOR EACH ROW EXECUTE FUNCTION validate_plan_version_end_after_subscribers();
            SELECT adopt_integrity_check('validate_plan_version_end_after_subscribers()');
            SQL);

        LifecycleSchema::freezeColumns('plan_versions', ['version_no'], editableStatuses: [], name: 'number');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_plan_versions_freeze_number ON plan_versions;
            DROP TRIGGER IF EXISTS trg_plan_versions_end_after_subscribers ON plan_versions;
            DROP FUNCTION IF EXISTS validate_plan_version_end_after_subscribers();
            DROP TRIGGER IF EXISTS trg_plan_versions_number ON plan_versions;
            DROP FUNCTION IF EXISTS validate_plan_version_number();
            SQL);
    }
};
