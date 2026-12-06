<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A SaaS payment pays an open invoice in its currency, never more than it
 * owes, and the invoice says what its payments say (owner decision D73-3,
 * design V7.37). Measured before: an invoice paid with a third of its total,
 * a succeeded payment of 1,000,000, a USD payment on a BDT invoice, a payment
 * on a void invoice, succeeded -> pending, the amount of a succeeded payment
 * changed, a method outside the catalogue.
 *
 * - The method is a code of payment_method_catalog.
 * - The currency is the invoice's (composite foreign key on id, currency).
 * - Enforced transitions (platform.subscription.manage): pending ->
 *   succeeded, failed; succeeded -> refunded (all of it given back).
 * - A pending or succeeded payment needs an issued, partially paid or overdue
 *   invoice (generic requireParentStatus()).
 * - What a payment says (invoice, amount, currency, method, reference, time)
 *   is fixed once it is decided.
 * - saas_invoice_balance(invoice) gives total, paid (succeeded payments) and
 *   due, for the database, the platform's actions and the SaaS Invoices page.
 *   Paid never exceeds the total (the invoice row is locked, so two payments
 *   cannot pass at once).
 * - The invoice's status matches its balance, as invoice_balance() does for
 *   customer invoices, and a void or draft invoice has nothing paid. Checked
 *   when the invoice changes status, and again at COMMIT after a payment
 *   changed, so the platform moves the invoice in the same transaction.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE saas_payments
              ADD CONSTRAINT fk_saas_payments_method FOREIGN KEY (method) REFERENCES payment_method_catalog(code);
            ALTER TABLE saas_invoices
              ADD CONSTRAINT uq_saas_invoices_id_currency UNIQUE (id, currency);
            ALTER TABLE saas_payments
              ADD CONSTRAINT fk_saas_payments_invoice_currency
                FOREIGN KEY (saas_invoice_id, currency) REFERENCES saas_invoices(id, currency);

            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'saas_payments';
            INSERT INTO status_transitions (entity_name, from_code, to_code, permission_code) VALUES
              ('saas_payments', 'pending',   'succeeded', 'platform.subscription.manage'),
              ('saas_payments', 'pending',   'failed',    'platform.subscription.manage'),
              ('saas_payments', 'succeeded', 'refunded',  'platform.subscription.manage');

            CREATE OR REPLACE FUNCTION saas_invoice_balance(p_invoice_id BIGINT)
            RETURNS TABLE(total NUMERIC(14,2), paid NUMERIC(14,2), due NUMERIC(14,2))
            LANGUAGE sql STABLE AS $$
              SELECT i.total, p.total, i.total - p.total
              FROM saas_invoices i
              CROSS JOIN LATERAL (
                SELECT COALESCE(sum(x.amount), 0)::NUMERIC(14,2) AS total FROM saas_payments x
                WHERE x.saas_invoice_id = i.id AND x.status = 'succeeded' AND NOT x.is_deleted) p
              WHERE i.id = p_invoice_id
            $$;

            CREATE OR REPLACE FUNCTION saas_invoice_status_matches_balance(p_status TEXT, p_paid NUMERIC, p_due NUMERIC)
            RETURNS BOOLEAN LANGUAGE sql IMMUTABLE AS $$
              SELECT invoice_status_matches_balance(p_status, p_paid, p_due)
                 AND (p_status NOT IN ('draft', 'void') OR p_paid = 0)
            $$;

            -- Paid never above the total.
            CREATE OR REPLACE FUNCTION guard_saas_invoice_balance() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE b RECORD;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NULL;
              END IF;
              PERFORM 1 FROM saas_invoices WHERE id = NEW.saas_invoice_id FOR UPDATE;
              SELECT * INTO b FROM saas_invoice_balance(NEW.saas_invoice_id);
              IF b.due < 0 THEN
                RAISE EXCEPTION 'SaaS invoice % of % would be paid beyond its total: % paid', NEW.saas_invoice_id, b.total, b.paid
                  USING HINT = 'Record only what the invoice still owes.';
              END IF;
              RETURN NULL;
            END; $$;
            CREATE TRIGGER trg_saas_payments_invoice_balance
            AFTER INSERT OR UPDATE OF status, amount ON saas_payments
            FOR EACH ROW EXECUTE FUNCTION guard_saas_invoice_balance();

            CREATE OR REPLACE FUNCTION assert_saas_invoice_status_matches_balance(p_invoice_id BIGINT, p_status TEXT)
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE b RECORD;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN;
              END IF;
              SELECT * INTO b FROM saas_invoice_balance(p_invoice_id);
              IF FOUND AND NOT saas_invoice_status_matches_balance(p_status, b.paid, b.due) THEN
                RAISE EXCEPTION 'SaaS invoice % cannot be %: % paid and % due of %', p_invoice_id, p_status, b.paid, b.due, b.total
                  USING HINT = 'Move the invoice to the status its payments give, in the same transaction.';
              END IF;
            END; $$;

            CREATE OR REPLACE FUNCTION validate_saas_invoice_status_balance() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF TG_OP = 'INSERT' OR NEW.status IS DISTINCT FROM OLD.status THEN
                PERFORM assert_saas_invoice_status_matches_balance(NEW.id, NEW.status);
              END IF;
              RETURN NULL;
            END; $$;
            CREATE TRIGGER trg_saas_invoices_status_balance
            AFTER INSERT OR UPDATE OF status ON saas_invoices
            FOR EACH ROW EXECUTE FUNCTION validate_saas_invoice_status_balance();

            -- At COMMIT: a payment left its invoice's status true.
            CREATE OR REPLACE FUNCTION check_paid_saas_invoice_status() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              PERFORM assert_saas_invoice_status_matches_balance(i.id, i.status) FROM saas_invoices i WHERE i.id = NEW.saas_invoice_id;
              RETURN NULL;
            END; $$;
            CREATE CONSTRAINT TRIGGER trg_saas_payments_invoice_status
            AFTER INSERT OR UPDATE OF status ON saas_payments
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION check_paid_saas_invoice_status();

            SELECT lifecycle_allow_integrity_lock('saas_invoices');
            SELECT adopt_integrity_check('guard_saas_invoice_balance()');
            SELECT adopt_integrity_check('validate_saas_invoice_status_balance()');
            SELECT adopt_integrity_check('check_paid_saas_invoice_status()');
            SQL);

        LifecycleSchema::requireParentStatus('saas_payments', parent: 'saas_invoices', foreignKey: 'saas_invoice_id',
            parentStatuses: ['issued', 'partially_paid', 'overdue'], whenStatuses: ['pending', 'succeeded'], name: 'open_invoice');
        LifecycleSchema::freezeColumns('saas_payments',
            ['saas_invoice_id', 'amount', 'currency', 'method', 'provider_reference', 'paid_at'],
            editableStatuses: ['pending'], name: 'decided');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_saas_payments_freeze_decided ON saas_payments;
            DROP TRIGGER IF EXISTS trg_saas_payments_parent_open_invoice ON saas_payments;
            DROP TRIGGER IF EXISTS trg_saas_payments_invoice_status ON saas_payments;
            DROP FUNCTION IF EXISTS check_paid_saas_invoice_status();
            DROP TRIGGER IF EXISTS trg_saas_invoices_status_balance ON saas_invoices;
            DROP FUNCTION IF EXISTS validate_saas_invoice_status_balance();
            DROP FUNCTION IF EXISTS assert_saas_invoice_status_matches_balance(BIGINT, TEXT);
            DROP TRIGGER IF EXISTS trg_saas_payments_invoice_balance ON saas_payments;
            DROP FUNCTION IF EXISTS guard_saas_invoice_balance();
            DROP FUNCTION IF EXISTS saas_invoice_status_matches_balance(TEXT, NUMERIC, NUMERIC);
            DROP FUNCTION IF EXISTS saas_invoice_balance(BIGINT);
            REVOKE UPDATE (id) ON saas_invoices FROM gasflow_integrity;

            DELETE FROM status_transitions WHERE entity_name = 'saas_payments';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'saas_payments';

            ALTER TABLE saas_payments DROP CONSTRAINT IF EXISTS fk_saas_payments_invoice_currency;
            ALTER TABLE saas_invoices DROP CONSTRAINT IF EXISTS uq_saas_invoices_id_currency;
            ALTER TABLE saas_payments DROP CONSTRAINT IF EXISTS fk_saas_payments_method;
            SQL);
    }
};
