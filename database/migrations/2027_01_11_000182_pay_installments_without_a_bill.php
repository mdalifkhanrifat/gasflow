<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installments paid without a bill (Phase 9D-2, design V7.74; owner,
 * 2027-01-01): what a customer who left, or a customer of an earlier vendor,
 * still has to pay of an installation.
 *
 * - An allocation settles a bill or an installment, never both.
 * - An installment is owed directly when no bill can take it: on its due day
 *   and after it the customer does not live in the flat, or the vendor does
 *   not supply the building. One paid in part stays so.
 * - What it says is paid is what the payments put on it, checked at commit.
 *   It goes on no bill any more, unless the money is taken back in full.
 */
return new class extends Migration
{
    private const array WRITTEN = ['payment_id', 'invoice_id', 'building_id', 'customer_id', 'billing_mode', 'amount', 'allocated_at', 'allocated_by'];

    public function up(): void
    {
        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->foreignId('installation_installment_id')->nullable()->index('idx_allocations_installment')->constrained('installation_installments');
        });
        LifecycleSchema::freezeColumns('payment_allocations', [...self::WRITTEN, 'installation_installment_id'], editableStatuses: [], name: 'written');
        DB::unprepared(<<<'SQL'
            ALTER TABLE payment_allocations ALTER COLUMN invoice_id DROP NOT NULL;
            ALTER TABLE payment_allocations ADD CONSTRAINT ck_payment_allocations_target CHECK (num_nonnulls(invoice_id, installation_installment_id) = 1);
            CREATE UNIQUE INDEX uq_payment_allocation_installment ON payment_allocations(payment_id, installation_installment_id) WHERE status = 'active' AND NOT is_deleted;

            INSERT INTO status_transitions(entity_name, from_code, to_code) VALUES
              ('installation_installments', 'scheduled', 'partially_paid'),
              ('installation_installments', 'scheduled', 'paid'),
              ('installation_installments', 'partially_paid', 'scheduled'),
              ('installation_installments', 'paid', 'scheduled');

            CREATE OR REPLACE FUNCTION installment_owed_directly(p_installment_id BIGINT) RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                SELECT 1 FROM installation_installments p JOIN installation_agreements a ON a.id = p.installation_agreement_id
                 WHERE p.id = p_installment_id AND NOT p.is_deleted AND a.status IN ('active', 'defaulted')
                   AND ((p.status = 'partially_paid' AND p.invoice_line_id IS NULL)
                     OR (p.status = 'scheduled'
                       AND NOT EXISTS (SELECT 1 FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id WHERE l.id = p.invoice_line_id AND i.status <> 'void')
                       AND (NOT organization_supplied_building(a.organization_id, a.building_id, p.due_date, 'infinity')
                         OR NOT EXISTS (SELECT 1 FROM flat_occupancies o WHERE o.flat_id = a.flat_id AND o.customer_id = a.customer_id
                                           AND o.status <> 'cancelled' AND NOT o.is_deleted AND COALESCE(o.valid_to, 'infinity') >= p.due_date)))))
            $$;
            REVOKE EXECUTE ON FUNCTION installment_owed_directly(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION installment_owed_directly(BIGINT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION validate_direct_allocation() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE part RECORD; payment RECORD;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              PERFORM lock_billing_timeline(NEW.building_id);
              SELECT p.installment_no, a.agreement_no, a.building_id, a.customer_id, a.organization_id, a.currency INTO part
                FROM installation_installments p JOIN installation_agreements a ON a.id = p.installation_agreement_id WHERE p.id = NEW.installation_installment_id;
              SELECT building_id, customer_id, payee_organization_id, currency INTO payment FROM payments WHERE id = NEW.payment_id;
              -- A missing payment or installment is reported by its foreign key.
              IF part IS NULL OR payment IS NULL THEN
                RETURN NEW;
              END IF;
              IF (part.building_id, part.customer_id, part.organization_id, part.currency)
                 IS DISTINCT FROM (payment.building_id, payment.customer_id, payment.payee_organization_id, payment.currency) THEN
                RAISE EXCEPTION 'Payment % is not of the vendor, building, customer and currency of installation agreement %', NEW.payment_id, part.agreement_no;
              END IF;
              IF NOT installment_owed_directly(NEW.installation_installment_id) THEN
                RAISE EXCEPTION 'Installment % of agreement % is not owed directly', part.installment_no, part.agreement_no
                  USING HINT = 'It goes on a bill, is settled, or its agreement does not run: see installment_owed_directly().';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_direct_allocation()');
            CREATE TRIGGER trg_validate_direct_allocation BEFORE INSERT ON payment_allocations
              FOR EACH ROW WHEN (NEW.installation_installment_id IS NOT NULL) EXECUTE FUNCTION validate_direct_allocation();

            CREATE OR REPLACE FUNCTION check_direct_installment() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE part RECORD; direct NUMERIC;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NULL;
              END IF;
              SELECT * INTO part FROM installation_installments
               WHERE id = CASE TG_TABLE_NAME WHEN 'payment_allocations' THEN to_jsonb(NEW) ->> 'installation_installment_id' ELSE to_jsonb(NEW) ->> 'id' END::BIGINT;
              SELECT COALESCE(sum(amount), 0) INTO direct FROM payment_allocations
               WHERE installation_installment_id = part.id AND status = 'active' AND NOT is_deleted;
              IF direct <> (CASE WHEN part.invoice_line_id IS NULL THEN part.paid_amount ELSE 0 END) THEN
                RAISE EXCEPTION 'Installment % of agreement % says % is paid, the payments put % on it directly',
                  part.installment_no, part.installation_agreement_id, part.paid_amount, direct
                  USING HINT = 'Write both in the same transaction; one that is paid directly is on no bill.';
              END IF;
              RETURN NULL;
            END; $$;
            SELECT adopt_integrity_check('check_direct_installment()');
            CREATE CONSTRAINT TRIGGER trg_payment_allocations_direct AFTER INSERT OR UPDATE OF status ON payment_allocations
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.installation_installment_id IS NOT NULL) EXECUTE FUNCTION check_direct_installment();
            CREATE CONSTRAINT TRIGGER trg_installation_installments_direct AFTER INSERT OR UPDATE OF paid_amount, status, invoice_line_id ON installation_installments
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_direct_installment();
            SQL);
        $this->checkBills("'scheduled', 'waived', 'partially_paid', 'paid'", <<<'SQL'
              IF TG_OP = 'UPDATE' AND NEW.status = 'scheduled' AND OLD.status IN ('partially_paid', 'paid') AND OLD.invoice_line_id IS NOT NULL THEN
                RAISE EXCEPTION 'Installment % is on a bill: it is invoiced again, not scheduled', NEW.installment_no;
              END IF;

            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_installation_installments_direct ON installation_installments;
            DROP TRIGGER trg_payment_allocations_direct ON payment_allocations;
            DROP TRIGGER trg_validate_direct_allocation ON payment_allocations;
            DROP FUNCTION check_direct_installment();
            DROP FUNCTION validate_direct_allocation();
            DROP FUNCTION installment_owed_directly(BIGINT);
            DELETE FROM status_transitions WHERE entity_name = 'installation_installments'
               AND (from_code, to_code) IN (('scheduled', 'partially_paid'), ('scheduled', 'paid'), ('partially_paid', 'scheduled'), ('paid', 'scheduled'));
            ALTER TABLE payment_allocations DROP CONSTRAINT ck_payment_allocations_target;
            ALTER TABLE payment_allocations ALTER COLUMN invoice_id SET NOT NULL;
            SQL);
        $this->checkBills("'scheduled', 'waived'");
        LifecycleSchema::freezeColumns('payment_allocations', self::WRITTEN, editableStatuses: [], name: 'written');
        Schema::table('payment_allocations', function (Blueprint $table): void {
            $table->dropColumn('installation_installment_id');
        });
    }

    /**
     * validate_installment_bill() of V7.69, with the statuses an installment may have without a bill.
     *
     * @param  literal-string  $withoutBill
     * @param  literal-string  $also
     */
    private function checkBills(string $withoutBill, string $also = ''): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION validate_installment_bill() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE line RECORD; agreement RECORD; old_bill TEXT;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
            SQL."\n".$also.'  IF NEW.invoice_line_id IS NULL AND NEW.status NOT IN ('.$withoutBill.") THEN\n".<<<'SQL'
                RAISE EXCEPTION 'Installment % is % without the invoice line that bills it', NEW.installment_no, NEW.status;
              END IF;
              IF TG_OP = 'UPDATE' THEN
                IF (NEW.invoice_line_id, NEW.status) IS NOT DISTINCT FROM (OLD.invoice_line_id, OLD.status) THEN
                  RETURN NEW;
                END IF;
                PERFORM lock_billing_timeline(NEW.building_id);
                IF OLD.invoice_line_id IS NOT NULL AND (NEW.status = 'waived' OR NEW.invoice_line_id IS DISTINCT FROM OLD.invoice_line_id) THEN
                  SELECT i.invoice_no INTO old_bill FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id
                   WHERE l.id = OLD.invoice_line_id AND i.status NOT IN ('draft', 'void');
                  IF FOUND THEN
                    RAISE EXCEPTION 'Installment % is on invoice %', NEW.installment_no, old_bill USING HINT = 'Correct the bill with a credit note.';
                  END IF;
                END IF;
              END IF;
              IF NEW.invoice_line_id IS NULL OR NEW.status = 'waived' THEN
                RETURN NEW;
              END IF;

              SELECT l.line_type, l.line_total, i.building_id, i.flat_id, i.customer_id, i.status, i.invoice_no, c.ends_on,
                     invoice_payee_organization_id(i.id) AS payee INTO line
                FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id JOIN billing_cycles c ON c.id = i.billing_cycle_id WHERE l.id = NEW.invoice_line_id;
              -- A missing line is reported by its foreign key.
              IF NOT FOUND THEN
                RETURN NEW;
              END IF;
              SELECT organization_id, flat_id, customer_id INTO agreement FROM installation_agreements WHERE id = NEW.installation_agreement_id;
              IF line.line_type <> 'installation_emi' THEN
                RAISE EXCEPTION 'Installment % is billed by an installation_emi line, not a % line', NEW.installment_no, line.line_type;
              END IF;
              IF (line.building_id, line.payee, line.flat_id, line.customer_id)
                 IS DISTINCT FROM (NEW.building_id, agreement.organization_id, agreement.flat_id, agreement.customer_id) THEN
                RAISE EXCEPTION 'Invoice % is not of the vendor, flat and customer of installment %', line.invoice_no, NEW.installment_no;
              END IF;
              IF line.line_total <> NEW.amount THEN
                RAISE EXCEPTION 'Installment % is %, its invoice line %', NEW.installment_no, NEW.amount, line.line_total;
              END IF;
              IF NEW.due_date > line.ends_on THEN
                RAISE EXCEPTION 'Installment % is due on %, after the days of invoice % end on %', NEW.installment_no, NEW.due_date, line.invoice_no, line.ends_on;
              END IF;
              IF NEW.status <> 'scheduled' AND NOT line.status = ANY (invoice_issued_statuses()) THEN
                RAISE EXCEPTION 'Installment % is % once its invoice is issued, not while that is %', NEW.installment_no, NEW.status, line.status;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installment_bill()');
            SQL);
    }
};
