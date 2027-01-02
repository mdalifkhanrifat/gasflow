<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A link opens one bill without signing in (Phase 10A, design V7.78; owner,
 * 2027-01-02: one bill, 30 days, made and revoked by whoever bills it, a new
 * one ends the one before). Measured before: a member without any billing
 * permission could make a link of ten years, and nobody could open one, as a
 * visitor has no organization.
 *
 * - Made and revoked with billing.manage in the building of the bill, only by
 *   the organization that collects it, and made only on a plan with the
 *   guest link feature. It lasts 30 days at most; a bill has one active link.
 * - open_guest_link(token hash): the bill of an active link and who collects
 *   it, nothing otherwise. An integrity task, as the visitor is nobody; it
 *   notes the opening, once a day, so 100 uses outlast the 30 days.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE guest_access_links ADD CONSTRAINT ck_guest_access_links_longest CHECK (expires_at <= created_at + INTERVAL '30 days');
            CREATE UNIQUE INDEX uq_guest_access_links_active ON guest_access_links (invoice_id) WHERE status = 'active' AND NOT is_deleted;

            ALTER POLICY guest_access_links_scope ON guest_access_links
              WITH CHECK (invoice_payee_organization_id(invoice_id) = app_current_organization_id());

            -- Not on every update: open_guest_link() counts the opening of a visitor, who has no permission.
            CREATE TRIGGER trg_guest_access_links_0_perm_revoke BEFORE UPDATE OF status, revoked_at ON guest_access_links
            FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_permission('billing.manage', 'invoice_id', 'invoices', 'UPDATE');

            GRANT UPDATE (use_count, last_used_at) ON guest_access_links TO gasflow_integrity;

            CREATE OR REPLACE FUNCTION open_guest_link(p_token_hash TEXT) RETURNS TABLE (invoice_id BIGINT, organization_id BIGINT) LANGUAGE plpgsql AS $$
            DECLARE
              link RECORD;
            BEGIN
              SELECT l.id, l.invoice_id, l.last_used_at INTO link FROM guest_access_links l
               WHERE l.token_hash = p_token_hash AND l.status = 'active' AND NOT l.is_deleted AND l.expires_at > now();
              IF NOT FOUND THEN
                RETURN;
              END IF;
              UPDATE guest_access_links l SET use_count = l.use_count + 1, last_used_at = now()
               WHERE l.id = link.id AND l.use_count < l.max_uses
                 AND (l.last_used_at IS NULL OR l.last_used_at <= now() - INTERVAL '1 day');
              RETURN QUERY SELECT link.invoice_id, invoice_payee_organization_id(link.invoice_id);
            END; $$;
            REVOKE EXECUTE ON FUNCTION open_guest_link(TEXT) FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION open_guest_link(TEXT) TO gasflow_app;
            SELECT adopt_integrity_task('open_guest_link(text)');
            SQL);
        LifecycleSchema::requirePermission('guest_access_links', 'billing.manage', ['INSERT'], 'invoice_id', 'invoices', first: true);
        LifecycleSchema::requireFeature('guest_access_links', 'portal.guest_magic_link', ['INSERT'], 'invoice_id', 'invoices');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_guest_access_links_feature_portal_guest_magic_link ON guest_access_links;
            DROP TRIGGER trg_guest_access_links_0_perm_billing_manage ON guest_access_links;
            DROP FUNCTION open_guest_link(TEXT);
            REVOKE UPDATE (use_count, last_used_at) ON guest_access_links FROM gasflow_integrity;
            DROP TRIGGER trg_guest_access_links_0_perm_revoke ON guest_access_links;
            DROP POLICY guest_access_links_scope ON guest_access_links;
            CREATE POLICY guest_access_links_scope ON guest_access_links
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = guest_access_links.invoice_id));
            DROP INDEX uq_guest_access_links_active;
            ALTER TABLE guest_access_links DROP CONSTRAINT ck_guest_access_links_longest;
            SQL);
    }
};
