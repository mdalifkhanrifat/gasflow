<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Installments follow the money of their bill (Phase 9B, design V7.72;
 * owner, 2027-01-01: gas and charges first, installments last, the earliest
 * first). Until now a part was paid by whatever was written.
 *
 * - invoice_installment_shares() gives what is settled of each part on a
 *   bill: what is still due is owed by the latest parts.
 * - At COMMIT the parts of a bill say so after every allocation and credit
 *   note, also when one is taken back, so a paid part is no longer final.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION invoice_installment_shares(p_invoice_id BIGINT)
            RETURNS TABLE(installment_id BIGINT, settled NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT p.id, p.amount - least(p.amount, greatest(0, b.due - COALESCE(sum(p.amount) OVER (
                       ORDER BY p.due_date DESC, p.id DESC ROWS BETWEEN UNBOUNDED PRECEDING AND 1 PRECEDING), 0)))
                FROM invoice_lines l
                JOIN installation_installments p ON p.invoice_line_id = l.id AND NOT p.is_deleted
                CROSS JOIN invoice_balance(p_invoice_id) b
               WHERE l.invoice_id = p_invoice_id AND l.line_type = 'installation_emi' AND NOT l.is_deleted
            $$;
            REVOKE EXECUTE ON FUNCTION invoice_installment_shares(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION invoice_installment_shares(BIGINT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            -- Credited in full before now: nothing is due, so it is never overdue.
            -- The owner sees no row under forced row-level security.
            ALTER TABLE invoices NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE credit_notes NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE payment_allocations NO FORCE ROW LEVEL SECURITY;
            UPDATE invoices i SET status = 'paid'
             WHERE i.status = 'issued' AND NOT i.is_deleted AND (SELECT due FROM invoice_balance(i.id)) = 0;
            SET CONSTRAINTS ALL IMMEDIATE;
            ALTER TABLE invoices FORCE ROW LEVEL SECURITY;
            ALTER TABLE credit_notes FORCE ROW LEVEL SECURITY;
            ALTER TABLE payment_allocations FORCE ROW LEVEL SECURITY;
            SET CONSTRAINTS ALL DEFERRED;

            UPDATE status_definitions SET is_terminal = false WHERE entity_name = 'installation_installments' AND code = 'paid';
            INSERT INTO status_transitions(entity_name, from_code, to_code) VALUES
              ('installation_installments', 'paid', 'partially_paid'),
              ('installation_installments', 'paid', 'invoiced'),
              ('installation_installments', 'partially_paid', 'invoiced');

            CREATE OR REPLACE FUNCTION check_installments_settled() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE odd RECORD;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NULL;
              END IF;
              SELECT p.installment_no, p.paid_amount, s.settled INTO odd
                FROM invoice_installment_shares(NEW.invoice_id) s JOIN installation_installments p ON p.id = s.installment_id
               WHERE p.paid_amount <> s.settled LIMIT 1;
              IF FOUND THEN
                RAISE EXCEPTION 'Installment % on invoice % says % is paid, its bill %', odd.installment_no, NEW.invoice_id, odd.paid_amount, odd.settled
                  USING HINT = 'Take it from invoice_installment_shares(), in the same transaction.';
              END IF;
              RETURN NULL;
            END; $$;
            SELECT adopt_integrity_check('check_installments_settled()');
            CREATE CONSTRAINT TRIGGER trg_payment_allocations_installments AFTER INSERT OR UPDATE OF status ON payment_allocations
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_installments_settled();
            CREATE CONSTRAINT TRIGGER trg_credit_notes_installments AFTER INSERT OR UPDATE OF status ON credit_notes
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_installments_settled();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_credit_notes_installments ON credit_notes;
            DROP TRIGGER trg_payment_allocations_installments ON payment_allocations;
            DROP FUNCTION check_installments_settled();
            DROP FUNCTION invoice_installment_shares(BIGINT);
            DELETE FROM status_transitions WHERE entity_name = 'installation_installments'
               AND (from_code, to_code) IN (('paid', 'partially_paid'), ('paid', 'invoiced'), ('partially_paid', 'invoiced'));
            UPDATE status_definitions SET is_terminal = true WHERE entity_name = 'installation_installments' AND code = 'paid';
            SQL);
    }
};
