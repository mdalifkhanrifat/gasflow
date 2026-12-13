<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What the platform changed in an organization's own records (owner decision
 * D79, design V7.43). The platform writes subscriptions and SaaS invoices
 * without an organization context, so their trail entries are read only by
 * their actor and the super admin (D60, V7.28), while whoever reads a record
 * may read its history (D78-3).
 *
 * - platform_written_changes(entity, record key): narrow integrity lookup
 *   for a holder of subscription.view, in the organization that owns the
 *   building: what changed (old and new values; none for the creation), when
 *   and why, and whether the system did it. Never who, from which device or
 *   where. Only building_subscriptions and saas_invoices; another entity the
 *   platform writes for a tenant joins as a branch of the CASE.
 *
 * The trails' own policies stay as they are. Anybody else gets no rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION platform_written_changes(p_entity TEXT, p_record_key TEXT)
            RETURNS TABLE (id BIGINT, changed_at TIMESTAMPTZ, operation TEXT, old_values JSONB, new_values JSONB,
                           by_system BOOLEAN, reason TEXT)
            LANGUAGE sql STABLE AS $$
              SELECT d.id, d.changed_at, d.operation::TEXT, d.old_values,
                     CASE WHEN d.operation <> 'insert' THEN d.new_values END, d.actor_user_id IS NULL, d.reason
                FROM data_change_logs d
               WHERE d.entity_name = p_entity AND d.record_key = p_record_key
                 AND d.organization_id IS NULL
                 -- What the caller already reads in the trail itself (D60) is not repeated.
                 AND d.actor_user_id IS DISTINCT FROM app_current_user_id()
                 AND NOT app_current_user_is_platform_admin()
                 AND 'subscription.view' IN (SELECT app_current_user_permissions(NULL))
                 AND EXISTS (
                   SELECT 1 FROM building_subscriptions s JOIN buildings b ON b.id = s.building_id
                    WHERE b.tenant_organization_id = app_current_organization_id()
                      AND s.id = CASE p_entity
                            WHEN 'building_subscriptions' THEN p_record_key::BIGINT
                            WHEN 'saas_invoices' THEN (SELECT i.building_subscription_id FROM saas_invoices i WHERE i.id = p_record_key::BIGINT)
                          END)
            $$;

            REVOKE EXECUTE ON FUNCTION platform_written_changes(TEXT, TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform_written_changes(TEXT, TEXT) TO gasflow_app;
            SELECT adopt_integrity_lookup('platform_written_changes(text, text)');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION IF EXISTS platform_written_changes(TEXT, TEXT)');
    }
};
