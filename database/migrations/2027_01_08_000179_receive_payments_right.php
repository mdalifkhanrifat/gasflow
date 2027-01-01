<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money received from customers (Phase 9A, design V7.71; owner, 2027-01-01).
 * Measured before (doc/plan/probe-9.php): any member of either side, also
 * without a role, wrote that a vendor had received money; another vendor with
 * access read and changed it; a payment was of next year or of 1999, by bKash
 * without its transaction number; a payment taken off a bill could never be
 * put on it again; and a bill was overdue before its due date.
 *
 * - A payment, its allocations, attempts and refunds are written by who
 *   collects it (payee_organization_id) with payment.record, and read by the
 *   building's organization too. Who reverses, refunds and writes off is left
 *   to the API, as for other steps.
 * - A received payment names who received it, a day that has come and on which
 *   the vendor supplied the building already, and, unless it is cash, the
 *   reference of the bank or wallet; one reference counts once.
 * - Its number is unique within its payee, whose payments are all it can see.
 */
return new class extends Migration
{
    private const array TABLES = ['payments' => null, 'payment_allocations' => null, 'payment_attempts' => 'payments', 'refunds' => 'payments'];

    private const array RECEIVED = ['public_id', 'building_id', 'customer_id', 'payment_no', 'amount', 'currency', 'method', 'billing_mode', 'payee_organization_id', 'received_by', 'received_at'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES ('payment.record', 'Record the money received from customers and the bills it settles');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
             WHERE (r.code IN ('organization.admin', 'building.manager') AND p.code = 'payment.record')
                OR (r.code = 'organization.admin' AND p.code IN ('payment.reverse', 'payment.refund', 'invoice.write_off'));

            ALTER TABLE payments
              ADD COLUMN reference VARCHAR(180),
              ADD CONSTRAINT ck_payments_reference CHECK (btrim(reference) <> ''),
              DROP CONSTRAINT payments_payment_no_unique,
              ADD CONSTRAINT uq_payment_no UNIQUE (payee_organization_id, payment_no);
            -- A failed or reversed one may be written again.
            CREATE UNIQUE INDEX uq_payment_reference ON payments (payee_organization_id, method, upper(btrim(reference)))
              WHERE reference IS NOT NULL AND status NOT IN ('failed', 'reversed') AND NOT is_deleted;
            ALTER TABLE payment_allocations DROP CONSTRAINT payment_allocations_payment_id_invoice_id_unique;
            CREATE UNIQUE INDEX uq_payment_allocation_active ON payment_allocations (payment_id, invoice_id) WHERE status = 'active' AND NOT is_deleted;

            DROP POLICY tenant_scope_payments ON payments;
            CREATE POLICY tenant_scope_payments ON payments
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = payments.building_id
                       AND app_current_organization_id() IN (payments.payee_organization_id, b.tenant_organization_id)))
              WITH CHECK (payee_organization_id = app_current_organization_id()
                       AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = payments.building_id));

            CREATE OR REPLACE FUNCTION validate_payment_received() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE supplies_since DATE; received_on DATE;
            BEGIN
              IF lifecycle_override_active() OR NEW.status <> 'succeeded' OR (TG_OP = 'UPDATE' AND OLD.status = 'succeeded') THEN
                RETURN NEW;
              END IF;
              IF NEW.reference IS NULL AND EXISTS (SELECT 1 FROM payment_method_catalog m WHERE m.code = NEW.method AND m.method_type NOT IN ('cash', 'other')) THEN
                RAISE EXCEPTION 'Payment % by % needs the reference of the transaction', NEW.payment_no, NEW.method;
              END IF;
              IF NEW.received_at > clock_timestamp() THEN
                RAISE EXCEPTION 'Payment % is received in the future, at %', NEW.payment_no, NEW.received_at;
              END IF;
              IF NEW.billing_mode = 'authorized_meter_billing' THEN
                SELECT (NEW.received_at AT TIME ZONE b.timezone)::DATE INTO received_on FROM buildings b WHERE b.id = NEW.building_id;
                SELECT min(a.valid_from) INTO supplies_since FROM building_vendor_assignments a
                 WHERE a.building_id = NEW.building_id AND a.vendor_organization_id = NEW.payee_organization_id
                   AND a.assignment_type = 'gas_vendor' AND NOT a.is_deleted;
                IF received_on < supplies_since THEN
                  RAISE EXCEPTION 'Payment % is received on %, before its vendor supplied building % (from %)', NEW.payment_no, received_on, NEW.building_id, supplies_since;
                END IF;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_payment_received()');
            CREATE TRIGGER trg_validate_payment_received BEFORE INSERT OR UPDATE OF status ON payments
              FOR EACH ROW EXECUTE FUNCTION validate_payment_received();
            SQL);
        foreach (['payment_allocations', 'payment_attempts', 'refunds'] as $table) {
            DB::unprepared(<<<SQL
                DROP POLICY {$table}_scope ON {$table};
                CREATE POLICY {$table}_scope ON {$table}
                  USING (EXISTS (SELECT 1 FROM payments p WHERE p.id = {$table}.payment_id))
                  WITH CHECK (EXISTS (SELECT 1 FROM payments p WHERE p.id = {$table}.payment_id AND p.payee_organization_id = app_current_organization_id()));
                SQL);
        }
        foreach (self::TABLES as $table => $parent) {
            LifecycleSchema::requirePermission($table, 'payment.record', ['INSERT', 'UPDATE'], $parent === null ? 'building_id' : 'payment_id', $parent, first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE'], $parent === null ? 'building_id' : 'payment_id', $parent);
        }
        LifecycleSchema::stampActorWhenStatus('payments', 'received_by', ['succeeded']);
        LifecycleSchema::freezeColumns('payments', [...self::RECEIVED, 'reference'], editableStatuses: ['initiated', 'pending'], name: 'received');
        DB::unprepared($this->statusBalance(<<<'SQL'

                IF NEW.status = 'overdue' AND NEW.due_at >= now() AND NOT lifecycle_override_active() THEN
                  RAISE EXCEPTION 'Invoice % is due until %: it is not overdue yet', NEW.invoice_no, NEW.due_at;
                END IF;
            SQL));
    }

    public function down(): void
    {
        DB::unprepared($this->statusBalance(''));
        LifecycleSchema::freezeColumns('payments', self::RECEIVED, editableStatuses: ['initiated', 'pending'], name: 'received');
        DB::unprepared('DROP TRIGGER trg_payments_stamp_received_by ON payments');
        foreach (array_keys(self::TABLES) as $table) {
            DB::unprepared("DROP TRIGGER trg_{$table}_0_perm_payment_record ON {$table}; DROP TRIGGER trg_{$table}_feature_module_billing ON {$table};");
        }
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_validate_payment_received ON payments;
            DROP FUNCTION validate_payment_received();
            DROP POLICY tenant_scope_payments ON payments;
            CREATE POLICY tenant_scope_payments ON payments
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = payments.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = payments.building_id));
            DROP POLICY payment_allocations_scope ON payment_allocations;
            CREATE POLICY payment_allocations_scope ON payment_allocations
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = payment_allocations.building_id));
            DROP POLICY payment_attempts_scope ON payment_attempts;
            CREATE POLICY payment_attempts_scope ON payment_attempts USING (EXISTS (SELECT 1 FROM payments p WHERE p.id = payment_attempts.payment_id));
            DROP POLICY refunds_scope ON refunds;
            CREATE POLICY refunds_scope ON refunds USING (EXISTS (SELECT 1 FROM payments p WHERE p.id = refunds.payment_id));
            DROP INDEX uq_payment_allocation_active;
            ALTER TABLE payment_allocations ADD CONSTRAINT payment_allocations_payment_id_invoice_id_unique UNIQUE (payment_id, invoice_id);
            ALTER TABLE payments DROP CONSTRAINT uq_payment_no, ADD CONSTRAINT payments_payment_no_unique UNIQUE (payment_no), DROP COLUMN reference;
            DELETE FROM role_permissions WHERE permission_id IN (
              SELECT id FROM permissions WHERE code IN ('payment.record', 'payment.reverse', 'payment.refund', 'invoice.write_off'));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'payment.record';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }

    /**
     * validate_invoice_status_balance() of V7.20, with one more check.
     *
     * @param  literal-string  $check
     * @return literal-string
     */
    private function statusBalance(string $check): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION validate_invoice_status_balance() RETURNS TRIGGER
            LANGUAGE plpgsql SECURITY DEFINER SET search_path TO 'public', 'pg_temp' AS $$
            BEGIN
              IF NEW.status IS DISTINCT FROM OLD.status THEN
                PERFORM assert_invoice_status_matches_balance(NEW.id, NEW.status);{$check}
              END IF;
              RETURN NEW;
            END; $$;
            SQL;
    }
};
