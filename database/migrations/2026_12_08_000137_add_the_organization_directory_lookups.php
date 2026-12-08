<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The platform's organization directory (owner decision D73-4, design
 * V7.39): two narrow integrity lookups for platform.organization_directory,
 * answered without an organization context. Tenant rows stay closed: they
 * give counts and names, never members or tenant records, and the staff
 * switch still opens one organization read-only.
 *
 * - platform_organization_directory(): one row per organization that is
 *   not deleted: public id, code, name, type, status, created, the number
 *   of working members (active, not switched off) and of buildings it owns.
 * - platform_organization_buildings(public id): the buildings one
 *   organization owns, each with its running subscription (the one row the
 *   unique running index allows) and that subscription's plan, or none.
 *
 * Anybody else gets no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION platform_organization_directory()
            RETURNS TABLE (public_id TEXT, code TEXT, name TEXT, organization_type TEXT, status TEXT,
                           created_at TIMESTAMPTZ, member_count BIGINT, building_count BIGINT)
            LANGUAGE sql STABLE AS $$
              SELECT o.public_id::TEXT, o.code::TEXT, o.name::TEXT, o.organization_type::TEXT, o.status::TEXT, o.created_at,
                     (SELECT count(*) FROM organization_memberships m
                       WHERE m.organization_id = o.id AND m.status = 'active' AND m.is_active AND NOT m.is_deleted),
                     (SELECT count(*) FROM buildings b
                       WHERE b.tenant_organization_id = o.id AND NOT b.is_deleted)
                FROM organizations o
               WHERE NOT o.is_deleted
                 AND 'platform.organization_directory' IN (SELECT app_current_user_permissions(NULL))
            $$;

            CREATE OR REPLACE FUNCTION platform_organization_buildings(p_public_id TEXT)
            RETURNS TABLE (public_id TEXT, code TEXT, name TEXT, city TEXT, status TEXT, created_at TIMESTAMPTZ,
                           subscription_status TEXT, plan_code TEXT, plan_name TEXT, plan_version_no INTEGER,
                           billing_interval TEXT, subscription_starts_at TIMESTAMPTZ, subscription_period_end TIMESTAMPTZ)
            LANGUAGE sql STABLE AS $$
              SELECT b.public_id::TEXT, b.code::TEXT, b.name::TEXT, b.city::TEXT, b.status::TEXT, b.created_at,
                     bs.status::TEXT, sp.code::TEXT, sp.name::TEXT, pv.version_no, pv.billing_interval::TEXT,
                     bs.starts_at, bs.current_period_end
                FROM organizations o
                JOIN buildings b ON b.tenant_organization_id = o.id AND NOT b.is_deleted
                LEFT JOIN building_subscriptions bs ON bs.building_id = b.id AND bs.is_active AND NOT bs.is_deleted
                LEFT JOIN plan_versions pv ON pv.id = bs.plan_version_id
                LEFT JOIN saas_plans sp ON sp.id = pv.saas_plan_id
               WHERE o.public_id = p_public_id AND NOT o.is_deleted
                 AND 'platform.organization_directory' IN (SELECT app_current_user_permissions(NULL))
            $$;

            REVOKE EXECUTE ON FUNCTION platform_organization_directory(), platform_organization_buildings(TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform_organization_directory(), platform_organization_buildings(TEXT) TO gasflow_app;
            SELECT adopt_integrity_lookup('platform_organization_directory()');
            SELECT adopt_integrity_lookup('platform_organization_buildings(text)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform_organization_buildings(TEXT);
            DROP FUNCTION IF EXISTS platform_organization_directory();
            SQL);
    }
};
