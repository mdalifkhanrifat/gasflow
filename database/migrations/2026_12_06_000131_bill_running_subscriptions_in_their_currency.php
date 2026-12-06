<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A SaaS invoice bills a running subscription in its plan's currency and
 * follows its own state machine (owner decision D73-3, design V7.37).
 * Measured before: an invoice for a cancelled subscription, an invoice in
 * USD for a BDT plan, void -> paid.
 *
 * - Enforced transitions (platform.subscription.manage): draft -> issued,
 *   void; issued -> partially_paid, paid, overdue, void; partially_paid ->
 *   paid, overdue; overdue -> partially_paid, paid, void. After a refund an
 *   invoice shows its debt again (paid -> partially_paid, overdue, issued;
 *   partially_paid -> issued; with a reason), so paid is no longer final.
 *   Void is final. Which status the payments allow comes with them.
 * - No new invoice for a cancelled or expired subscription.
 * - The currency is the plan version's.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'saas_invoices';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code, requires_reason) VALUES
              ('saas_invoices', 'draft',          'issued',         'platform.subscription.manage', false),
              ('saas_invoices', 'draft',          'void',           'platform.subscription.manage', false),
              ('saas_invoices', 'issued',         'partially_paid', 'platform.subscription.manage', false),
              ('saas_invoices', 'issued',         'paid',           'platform.subscription.manage', false),
              ('saas_invoices', 'issued',         'overdue',        'platform.subscription.manage', false),
              ('saas_invoices', 'issued',         'void',           'platform.subscription.manage', false),
              ('saas_invoices', 'partially_paid', 'paid',           'platform.subscription.manage', false),
              ('saas_invoices', 'partially_paid', 'overdue',        'platform.subscription.manage', false),
              ('saas_invoices', 'overdue',        'partially_paid', 'platform.subscription.manage', false),
              ('saas_invoices', 'overdue',        'paid',           'platform.subscription.manage', false),
              ('saas_invoices', 'overdue',        'void',           'platform.subscription.manage', false),
              ('saas_invoices', 'paid',           'partially_paid', 'platform.subscription.manage', true),
              ('saas_invoices', 'paid',           'overdue',        'platform.subscription.manage', true),
              ('saas_invoices', 'paid',           'issued',         'platform.subscription.manage', true),
              ('saas_invoices', 'partially_paid', 'issued',         'platform.subscription.manage', true);
            UPDATE status_definitions SET is_terminal = false WHERE entity_name = 'saas_invoices' AND code = 'paid';

            CREATE OR REPLACE FUNCTION validate_saas_invoice_currency() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE plan_currency CHAR(3);
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT pv.currency INTO plan_currency
                FROM building_subscriptions bs JOIN plan_versions pv ON pv.id = bs.plan_version_id
               WHERE bs.id = NEW.building_subscription_id;
              -- A missing subscription is reported by its foreign key.
              IF FOUND AND NEW.currency IS DISTINCT FROM plan_currency THEN
                RAISE EXCEPTION 'SaaS invoice % is in %, but its subscription''s plan is in %', NEW.invoice_no, NEW.currency, plan_currency
                  USING HINT = 'Bill a subscription in the currency of its plan version.';
              END IF;
              RETURN NEW;
            END; $$;
            CREATE TRIGGER trg_saas_invoices_currency
            BEFORE INSERT OR UPDATE OF building_subscription_id, currency ON saas_invoices
            FOR EACH ROW EXECUTE FUNCTION validate_saas_invoice_currency();
            SELECT adopt_integrity_check('validate_saas_invoice_currency()');
            SQL);

        LifecycleSchema::refuseNewChildrenWhenParentClosed('saas_invoices', parent: 'building_subscriptions',
            foreignKey: 'building_subscription_id', closedStatuses: ['cancelled', 'expired']);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_saas_invoices_closed_parent_insert ON saas_invoices;
            DROP TRIGGER IF EXISTS trg_saas_invoices_currency ON saas_invoices;
            DROP FUNCTION IF EXISTS validate_saas_invoice_currency();
            UPDATE status_definitions SET is_terminal = true WHERE entity_name = 'saas_invoices' AND code = 'paid';
            DELETE FROM status_transitions WHERE entity_name = 'saas_invoices';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'saas_invoices';
            SQL);
    }
};
