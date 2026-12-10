<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The buildings the platform's subscription work names (owner decision D77,
 * design V7.41). Building rows stay closed to the platform outside an
 * organization context, while it reads and writes subscriptions without
 * one (V7.37): this narrow integrity lookup tells a holder of
 * platform.subscription.view or platform.subscription.manage which building
 * a subscription belongs to, and the id to subscribe one with.
 *
 * - platform_subscription_buildings(): every building, deleted ones flagged
 *   (their subscriptions stay history): id, public id, code, name, city,
 *   timezone, status and its owning organization's public id, code, name
 *   and status. Nothing of flats, customers or other tenant records.
 *
 * Anybody else gets no rows. Subscriptions themselves are still read under
 * their own row-level security and joined to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION platform_subscription_buildings()
            RETURNS TABLE (building_id BIGINT, public_id TEXT, code TEXT, name TEXT, city TEXT, timezone TEXT,
                           status TEXT, is_deleted BOOLEAN, organization_public_id TEXT, organization_code TEXT,
                           organization_name TEXT, organization_status TEXT)
            LANGUAGE sql STABLE AS $$
              SELECT b.id, b.public_id::TEXT, b.code::TEXT, b.name::TEXT, b.city::TEXT, b.timezone::TEXT,
                     b.status::TEXT, b.is_deleted, o.public_id::TEXT, o.code::TEXT, o.name::TEXT, o.status::TEXT
                FROM buildings b
                JOIN organizations o ON o.id = b.tenant_organization_id
               WHERE ARRAY(SELECT app_current_user_permissions(NULL))
                     && ARRAY['platform.subscription.view', 'platform.subscription.manage']::TEXT[]
            $$;

            REVOKE EXECUTE ON FUNCTION platform_subscription_buildings() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform_subscription_buildings() TO gasflow_app;
            SELECT adopt_integrity_lookup('platform_subscription_buildings()');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS platform_subscription_buildings()');
    }
};
