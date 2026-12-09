<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A new subscription only for a building of an active organization (owner
 * decision D75-6, design V7.40). Measured before (5D-0, P5a): a suspended
 * organization's building was subscribed. Running subscriptions are left
 * as they are when the organization is suspended later.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION validate_building_subscription_organization() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              o RECORD;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              -- Working = a status the catalogue marks active (pending is not), and not hidden.
              SELECT org.code, org.status, COALESCE(sd.implies_active, FALSE) AND NOT org.is_deleted AS working
                INTO o
                FROM buildings b
                JOIN organizations org ON org.id = b.tenant_organization_id
                LEFT JOIN status_definitions sd ON sd.entity_name = 'organizations' AND sd.code = org.status
               WHERE b.id = NEW.building_id;
              -- A missing building is reported by its foreign key.
              IF o.code IS NOT NULL AND NOT o.working THEN
                RAISE EXCEPTION 'Organization % is %: its buildings take no new subscription', o.code, o.status
                  USING HINT = 'Activate the organization first.';
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_building_subscriptions_organization
            BEFORE INSERT ON building_subscriptions
            FOR EACH ROW EXECUTE FUNCTION validate_building_subscription_organization();
            SELECT adopt_integrity_check('validate_building_subscription_organization()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_subscriptions_organization ON building_subscriptions;
            DROP FUNCTION IF EXISTS validate_building_subscription_organization();
            SQL);
    }
};
