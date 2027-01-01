<?php

use App\Enums\Lifecycle\RecordClass;
use App\Enums\Lifecycle\SoftDeletePolicy;
use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rules of the ledger of a gas vendor (Phase 9E, design V7.75; owner,
 * 2027-01-01): income at issue, ready-made accounts, no journals by hand,
 * months closed by the admin.
 *
 * - ledger_chart() has the accounts; open_ledger_accounts() opens them for an
 *   organization, which opens no others.
 * - ledger_entry() says what a bill, credit note, payment, allocation, refund
 *   or write-off is in the books. A journal says exactly that, on that day or,
 *   when its month is closed, on the first open one. So whoever may write the
 *   source may post it; ledger.post stays with no role.
 * - A journal is reversed once its source no longer stands, today.
 * - Months are closed one after the other (ledger.close) and not opened again.
 * - As row-level security, the rules on the source do not bind the owner of
 *   the tables.
 * - Numbers are unique in an organization, which cannot see those of others.
 */
return new class extends Migration
{
    private const array TYPES = ['invoice_issued', 'payment_received', 'payment_allocated', 'credit_note_applied', 'refund_issued', 'saas_subscription_paid', 'installation_settled', 'reversal'];

    private const array ACCOUNT = ['organization_id', 'building_id', 'code', 'account_type', 'currency'];

    public function up(): void
    {
        Schema::table('financial_accounts', fn (Blueprint $table) => $table->string('purpose', 40)->nullable());
        Schema::table('financial_journals', function (Blueprint $table): void {
            $table->dropUnique(['journal_no']);
            $table->unique(['organization_id', 'journal_no'], 'uq_financial_journal_no');
        });
        Schema::table('financial_transactions', function (Blueprint $table): void {
            $table->dropUnique(['transaction_no']);
            $table->unique(['organization_id', 'transaction_no'], 'uq_financial_transaction_no');
        });
        Schema::create('ledger_closings', function (Blueprint $table): void {
            $table->id()->generatedAs()->always();
            $table->foreignId('organization_id')->constrained();
            $table->date('month');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['organization_id', 'month'], 'uq_ledger_closing');
        });
        $this->allowTypes([...self::TYPES, 'invoice_written_off']);
        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX uq_financial_account_purpose ON financial_accounts(organization_id, purpose) WHERE purpose IS NOT NULL;
            ALTER TABLE financial_transactions ADD CONSTRAINT ck_fin_tx_written_off CHECK (transaction_type <> 'invoice_written_off' OR invoice_id IS NOT NULL);
            ALTER TABLE ledger_closings ADD CONSTRAINT ck_ledger_closings_month CHECK (EXTRACT(DAY FROM month) = 1);
            SQL);
        LifecycleSchema::attach('ledger_closings', module: 'ledger', class: RecordClass::Financial, softDelete: SoftDeletePolicy::Protected);
        LifecycleSchema::freezeColumns('ledger_closings', ['organization_id', 'month'], editableStatuses: [], name: 'written');
        LifecycleSchema::freezeColumns('financial_accounts', [...self::ACCOUNT, 'purpose'], editableStatuses: [], name: 'written');
        DB::unprepared(<<<'SQL'
            ALTER TABLE ledger_closings ENABLE ROW LEVEL SECURITY;
            ALTER TABLE ledger_closings FORCE ROW LEVEL SECURITY;
            CREATE POLICY ledger_closings_org_scope ON ledger_closings
              USING (organization_id = app_current_organization_id()) WITH CHECK (organization_id = app_current_organization_id());

            INSERT INTO permissions(code, description) VALUES ('ledger.close', 'Close a month of the books of the organization');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'organization.admin' AND p.code = 'ledger.close';

            CREATE OR REPLACE FUNCTION ledger_chart() RETURNS TABLE(purpose TEXT, code TEXT, name TEXT, account_type TEXT) LANGUAGE sql IMMUTABLE AS $$
              VALUES ('cash', '1000', 'Cash in hand', 'asset'),
                     ('bank', '1010', 'Bank', 'asset'),
                     ('wallet', '1020', 'Mobile wallets and gateways', 'asset'),
                     ('other_money', '1030', 'Money received otherwise', 'asset'),
                     ('receivable', '1100', 'Due from customers', 'asset'),
                     ('advances', '2000', 'Advances of customers', 'liability'),
                     ('gas_sales', '4000', 'Gas sales', 'revenue'),
                     ('service_charges', '4010', 'Service charges', 'revenue'),
                     ('installation_income', '4020', 'Installation income', 'revenue'),
                     ('credits_given', '4900', 'Credit notes given', 'revenue'),
                     ('written_off', '5000', 'Bills written off', 'expense')
            $$;

            CREATE OR REPLACE FUNCTION open_ledger_accounts(p_organization_id BIGINT) RETURNS VOID LANGUAGE sql AS $$
              INSERT INTO financial_accounts(organization_id, purpose, code, name, account_type)
              SELECT p_organization_id, c.purpose, c.code, c.name, c.account_type FROM ledger_chart() c
               WHERE NOT EXISTS (SELECT 1 FROM financial_accounts a WHERE a.organization_id = p_organization_id AND a.purpose = c.purpose)
              ON CONFLICT (organization_id, purpose) WHERE purpose IS NOT NULL DO NOTHING
            $$;

            CREATE OR REPLACE FUNCTION ledger_money_account(p_method TEXT) RETURNS TEXT LANGUAGE sql STABLE AS $$
              SELECT CASE m.method_type WHEN 'cash' THEN 'cash' WHEN 'bank' THEN 'bank' WHEN 'wallet' THEN 'wallet' WHEN 'gateway' THEN 'wallet' ELSE 'other_money' END
                FROM payment_method_catalog m WHERE m.code = p_method
            $$;

            -- No row: nothing to post, or no longer. Only the gas vendor's own billing.
            CREATE OR REPLACE FUNCTION ledger_entry(p_source_type TEXT, p_source_id BIGINT)
            RETURNS TABLE(transaction_type TEXT, organization_id BIGINT, building_id BIGINT, customer_id BIGINT, invoice_id BIGINT, payment_id BIGINT,
                          occurred_on DATE, currency CHAR(3), purpose TEXT, debit NUMERIC(14,2), credit NUMERIC(14,2)) LANGUAGE sql STABLE AS $$
              WITH moves(transaction_type, organization_id, building_id, customer_id, invoice_id, payment_id, at, currency, purpose, amount) AS (
                -- The bill, by what its lines are for. A tax line has no account: such a bill does not balance.
                SELECT 'invoice_issued', i.gas_vendor_organization_id, i.building_id, i.customer_id, i.id, NULL::BIGINT, i.issued_at, i.currency, m.purpose, m.amount
                  FROM invoices i CROSS JOIN LATERAL (
                    SELECT 'receivable', i.total
                    UNION ALL
                    SELECT k.purpose, -sum(l.line_total) FROM invoice_lines l
                      JOIN (VALUES ('gas_charge', 'gas_sales'), ('retro_adjustment', 'gas_sales'), ('service_charge', 'service_charges'), ('adjustment', 'service_charges'),
                                   ('discount', 'credits_given'), ('credit', 'credits_given'), ('installation_emi', 'installation_income')) k(line_type, purpose) ON k.line_type = l.line_type
                     WHERE l.invoice_id = i.id AND NOT l.is_deleted GROUP BY k.purpose) m(purpose, amount)
                 WHERE p_source_type = 'invoice' AND i.id = p_source_id AND i.billing_mode = 'authorized_meter_billing' AND i.status = ANY (invoice_issued_statuses()) AND NOT i.is_deleted
                UNION ALL
                SELECT 'invoice_written_off', i.gas_vendor_organization_id, i.building_id, i.customer_id, i.id, NULL, i.written_off_at, i.currency, m.purpose, m.amount
                  FROM invoices i CROSS JOIN invoice_balance(p_source_id) b CROSS JOIN LATERAL (VALUES ('written_off', b.due), ('receivable', -b.due)) m(purpose, amount)
                 WHERE p_source_type = 'invoice_write_off' AND i.id = p_source_id AND i.billing_mode = 'authorized_meter_billing' AND i.status = 'written_off' AND NOT i.is_deleted
                UNION ALL
                SELECT 'credit_note_applied', i.gas_vendor_organization_id, i.building_id, i.customer_id, i.id, NULL, n.approved_at, i.currency, m.purpose, m.amount
                  FROM credit_notes n JOIN invoices i ON i.id = n.invoice_id CROSS JOIN LATERAL (VALUES ('credits_given', n.amount), ('receivable', -n.amount)) m(purpose, amount)
                 WHERE p_source_type = 'credit_note' AND n.id = p_source_id AND i.billing_mode = 'authorized_meter_billing' AND n.status IN ('approved', 'applied') AND NOT n.is_deleted
                UNION ALL
                -- Received it is an advance; put on a bill or an installment it no longer is.
                SELECT 'payment_received', p.payee_organization_id, p.building_id, p.customer_id, NULL, p.id, p.received_at, p.currency, m.purpose, m.amount
                  FROM payments p CROSS JOIN LATERAL (VALUES (ledger_money_account(p.method), p.amount), ('advances', -p.amount)) m(purpose, amount)
                 WHERE p_source_type = 'payment' AND p.id = p_source_id AND p.billing_mode = 'authorized_meter_billing' AND p.status IN ('succeeded', 'refunded') AND NOT p.is_deleted
                UNION ALL
                SELECT CASE WHEN a.invoice_id IS NULL THEN 'installation_settled' ELSE 'payment_allocated' END, p.payee_organization_id, p.building_id, p.customer_id, a.invoice_id, p.id,
                       a.allocated_at, p.currency, m.purpose, m.amount
                  FROM payment_allocations a JOIN payments p ON p.id = a.payment_id
                 CROSS JOIN LATERAL (VALUES ('advances', a.amount), (CASE WHEN a.invoice_id IS NULL THEN 'installation_income' ELSE 'receivable' END, -a.amount)) m(purpose, amount)
                 WHERE p_source_type = 'payment_allocation' AND a.id = p_source_id AND p.billing_mode = 'authorized_meter_billing' AND a.status = 'active' AND NOT a.is_deleted
                UNION ALL
                SELECT 'refund_issued', p.payee_organization_id, p.building_id, p.customer_id, NULL, p.id, r.processed_at, p.currency, m.purpose, m.amount
                  FROM refunds r JOIN payments p ON p.id = r.payment_id CROSS JOIN LATERAL (VALUES ('advances', r.amount), (ledger_money_account(r.method), -r.amount)) m(purpose, amount)
                 WHERE p_source_type = 'refund' AND r.id = p_source_id AND p.billing_mode = 'authorized_meter_billing' AND r.status = 'completed' AND NOT r.is_deleted
              )
              SELECT m.transaction_type, m.organization_id, m.building_id, m.customer_id, m.invoice_id, m.payment_id, (m.at AT TIME ZONE b.timezone)::DATE, m.currency, m.purpose,
                     greatest(m.amount, 0)::NUMERIC(14,2), greatest(-m.amount, 0)::NUMERIC(14,2)
                FROM moves m JOIN buildings b ON b.id = m.building_id WHERE m.amount <> 0
            $$;

            -- The day an entry of that day is written on: the first open one when its month is closed.
            CREATE OR REPLACE FUNCTION ledger_day(p_organization_id BIGINT, p_day DATE) RETURNS DATE LANGUAGE sql STABLE AS $$
              SELECT greatest(p_day, (SELECT (max(c.month) + interval '1 month')::DATE FROM ledger_closings c WHERE c.organization_id = p_organization_id AND NOT c.is_deleted))
            $$;

            CREATE OR REPLACE FUNCTION ledger_binds_caller(p_table REGCLASS) RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT NOT (r.rolbypassrls OR r.oid = (SELECT c.relowner FROM pg_class c WHERE c.oid = p_table)) AND NOT lifecycle_override_active()
                FROM pg_roles r WHERE r.rolname = CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END
            $$;

            CREATE OR REPLACE FUNCTION validate_ledger_account() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NOT ledger_binds_caller(TG_RELID) THEN
                RETURN NEW;
              END IF;
              IF NEW.building_id IS NOT NULL OR NEW.status <> 'active' OR NOT NEW.is_active
                 OR NOT EXISTS (SELECT 1 FROM ledger_chart() c WHERE (c.purpose, c.code, c.account_type) = (NEW.purpose, NEW.code, NEW.account_type)) THEN
                RAISE EXCEPTION 'Account % is not one of the ready-made accounts', NEW.code USING HINT = 'They are in ledger_chart(), opened by open_ledger_accounts().';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_ledger_account()');
            CREATE TRIGGER trg_validate_ledger_account BEFORE INSERT OR UPDATE ON financial_accounts FOR EACH ROW EXECUTE FUNCTION validate_ledger_account();

            CREATE OR REPLACE FUNCTION validate_journal_source() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE entry RECORD; original RECORD; today DATE; expected DATE;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              -- A month is not closed while it is written in.
              PERFORM pg_advisory_xact_lock_shared(hashtextextended('ledger:' || NEW.organization_id, 0));
              IF ledger_day(NEW.organization_id, NEW.journal_date) <> NEW.journal_date THEN
                RAISE EXCEPTION 'Journal % is dated %, in a month that is closed', NEW.journal_no, NEW.journal_date USING HINT = 'Take the day from ledger_day().';
              END IF;
              IF NOT ledger_binds_caller(TG_RELID) THEN
                RETURN NEW;
              END IF;

              IF NEW.reversal_of_journal_id IS NOT NULL THEN
                SELECT j.* INTO original FROM financial_journals j WHERE j.id = NEW.reversal_of_journal_id;
                IF EXISTS (SELECT 1 FROM ledger_entry(original.source_type, original.source_id)) THEN
                  RAISE EXCEPTION 'Journal % is not reversed while its % % stands', original.journal_no, original.source_type, original.source_id;
                END IF;
                SELECT (now() AT TIME ZONE b.timezone)::DATE INTO today FROM buildings b WHERE b.id = original.building_id;
                expected := ledger_day(NEW.organization_id, today);
                IF (NEW.building_id, NEW.currency, NEW.journal_date) IS DISTINCT FROM (original.building_id, original.currency, expected) THEN
                  RAISE EXCEPTION 'Journal % reverses % in its building and currency, on %', NEW.journal_no, original.journal_no, expected;
                END IF;
                IF EXISTS ((SELECT l.account_id, l.building_id, l.customer_id, l.invoice_id, l.credit, l.debit FROM financial_journal_lines l WHERE l.journal_id = original.id AND NOT l.is_deleted
                            EXCEPT ALL SELECT l.account_id, l.building_id, l.customer_id, l.invoice_id, l.debit, l.credit FROM financial_journal_lines l WHERE l.journal_id = NEW.id AND NOT l.is_deleted)
                           UNION ALL
                           (SELECT l.account_id, l.building_id, l.customer_id, l.invoice_id, l.debit, l.credit FROM financial_journal_lines l WHERE l.journal_id = NEW.id AND NOT l.is_deleted
                            EXCEPT ALL SELECT l.account_id, l.building_id, l.customer_id, l.invoice_id, l.credit, l.debit FROM financial_journal_lines l WHERE l.journal_id = original.id AND NOT l.is_deleted)) THEN
                  RAISE EXCEPTION 'Journal % does not mirror journal %', NEW.journal_no, original.journal_no;
                END IF;
                RETURN NEW;
              END IF;

              SELECT * INTO entry FROM ledger_entry(NEW.source_type, NEW.source_id) LIMIT 1;
              IF NOT FOUND THEN
                RAISE EXCEPTION 'Journal % has nothing to post: % % does not stand', NEW.journal_no, NEW.source_type, NEW.source_id
                  USING HINT = 'ledger_entry() has the sources and their entries.';
              END IF;
              expected := ledger_day(NEW.organization_id, entry.occurred_on);
              IF (NEW.organization_id, NEW.building_id, NEW.currency, NEW.journal_date) IS DISTINCT FROM (entry.organization_id, entry.building_id, entry.currency, expected) THEN
                RAISE EXCEPTION 'Journal % is of organization % and building %, in %, on %', NEW.journal_no, entry.organization_id, entry.building_id, entry.currency, expected;
              END IF;
              IF EXISTS ((SELECT e.purpose, e.building_id, e.customer_id, e.invoice_id, e.debit, e.credit FROM ledger_entry(NEW.source_type, NEW.source_id) e
                          EXCEPT ALL SELECT a.purpose, l.building_id, l.customer_id, l.invoice_id, l.debit, l.credit
                                       FROM financial_journal_lines l JOIN financial_accounts a ON a.id = l.account_id WHERE l.journal_id = NEW.id AND NOT l.is_deleted)
                         UNION ALL
                         (SELECT a.purpose, l.building_id, l.customer_id, l.invoice_id, l.debit, l.credit
                            FROM financial_journal_lines l JOIN financial_accounts a ON a.id = l.account_id WHERE l.journal_id = NEW.id AND NOT l.is_deleted
                          EXCEPT ALL SELECT e.purpose, e.building_id, e.customer_id, e.invoice_id, e.debit, e.credit FROM ledger_entry(NEW.source_type, NEW.source_id) e)) THEN
                RAISE EXCEPTION 'The lines of journal % are not what % % is', NEW.journal_no, NEW.source_type, NEW.source_id USING HINT = 'Take them from ledger_entry().';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_journal_source()');
            -- Its lines are written while it is a draft.
            CREATE TRIGGER trg_validate_journal_source_insert BEFORE INSERT ON financial_journals
              FOR EACH ROW WHEN (NEW.status = 'posted') EXECUTE FUNCTION validate_journal_source();
            CREATE TRIGGER trg_validate_journal_source BEFORE UPDATE OF status ON financial_journals
              FOR EACH ROW WHEN (NEW.status = 'posted' AND OLD.status <> 'posted') EXECUTE FUNCTION validate_journal_source();

            CREATE OR REPLACE FUNCTION validate_transaction_source() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE expected RECORD;
            BEGIN
              IF NOT ledger_binds_caller(TG_RELID) THEN
                RETURN NEW;
              END IF;
              IF NEW.reversal_of_transaction_id IS NULL THEN
                SELECT e.transaction_type, e.building_id, e.customer_id, e.invoice_id, e.payment_id INTO expected FROM ledger_entry(NEW.source_type, NEW.source_id) e LIMIT 1;
              ELSE
                SELECT 'reversal'::TEXT AS transaction_type, t.building_id, t.customer_id, t.invoice_id, t.payment_id INTO expected
                  FROM financial_transactions t WHERE t.id = NEW.reversal_of_transaction_id;
              END IF;
              IF (NEW.transaction_type::TEXT, NEW.building_id, NEW.customer_id, NEW.invoice_id, NEW.payment_id)
                 IS DISTINCT FROM (expected.transaction_type, expected.building_id, expected.customer_id, expected.invoice_id, expected.payment_id) THEN
                RAISE EXCEPTION 'Transaction % is not what % % is', NEW.transaction_no, NEW.source_type, NEW.source_id USING HINT = 'Take it from ledger_entry().';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_transaction_source()');
            CREATE TRIGGER trg_validate_transaction_source BEFORE INSERT ON financial_transactions FOR EACH ROW EXECUTE FUNCTION validate_transaction_source();

            CREATE OR REPLACE FUNCTION validate_ledger_closing() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE latest DATE;
            BEGIN
              PERFORM pg_advisory_xact_lock(hashtextextended('ledger:' || NEW.organization_id, 0));
              IF (NEW.month + interval '1 month')::DATE > (now() AT TIME ZONE 'UTC')::DATE THEN
                RAISE EXCEPTION 'Month % is not over yet', to_char(NEW.month, 'YYYY-MM');
              END IF;
              SELECT max(month) INTO latest FROM ledger_closings WHERE organization_id = NEW.organization_id AND NOT is_deleted;
              IF NEW.month <> (latest + interval '1 month')::DATE THEN
                RAISE EXCEPTION 'The next month to close is %, not %', to_char(latest + interval '1 month', 'YYYY-MM'), to_char(NEW.month, 'YYYY-MM');
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_ledger_closing()');
            CREATE TRIGGER trg_validate_ledger_closing BEFORE INSERT ON ledger_closings FOR EACH ROW EXECUTE FUNCTION validate_ledger_closing();

            REVOKE EXECUTE ON FUNCTION ledger_chart(), open_ledger_accounts(BIGINT), ledger_money_account(TEXT), ledger_entry(TEXT, BIGINT), ledger_day(BIGINT, DATE), ledger_binds_caller(REGCLASS) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION ledger_chart(), open_ledger_accounts(BIGINT), ledger_money_account(TEXT), ledger_entry(TEXT, BIGINT), ledger_day(BIGINT, DATE), ledger_binds_caller(REGCLASS)
              TO gasflow_app, gasflow_maintenance, gasflow_integrity;
            SQL);
        LifecycleSchema::requirePermission('ledger_closings', 'ledger.close', ['INSERT', 'UPDATE'], first: true);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_validate_transaction_source ON financial_transactions;
            DROP TRIGGER trg_validate_journal_source ON financial_journals;
            DROP TRIGGER trg_validate_journal_source_insert ON financial_journals;
            DROP TRIGGER trg_validate_ledger_account ON financial_accounts;
            DROP TABLE ledger_closings;
            DROP FUNCTION validate_ledger_closing(), validate_transaction_source(), validate_journal_source(), validate_ledger_account(), ledger_binds_caller(REGCLASS),
              ledger_day(BIGINT, DATE), ledger_entry(TEXT, BIGINT), ledger_money_account(TEXT), open_ledger_accounts(BIGINT), ledger_chart();
            DELETE FROM lifecycle_entities WHERE entity_name = 'ledger_closings';
            DELETE FROM role_permissions WHERE permission_id = (SELECT id FROM permissions WHERE code = 'ledger.close');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'ledger.close';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            ALTER TABLE financial_transactions DROP CONSTRAINT ck_fin_tx_written_off;
            SQL);
        $this->allowTypes(self::TYPES);
        LifecycleSchema::freezeColumns('financial_accounts', self::ACCOUNT, editableStatuses: [], name: 'written');
        Schema::table('financial_transactions', function (Blueprint $table): void {
            $table->dropUnique('uq_financial_transaction_no');
            $table->unique('transaction_no');
        });
        Schema::table('financial_journals', function (Blueprint $table): void {
            $table->dropUnique('uq_financial_journal_no');
            $table->unique('journal_no');
        });
        Schema::table('financial_accounts', fn (Blueprint $table) => $table->dropColumn('purpose'));
    }

    /** @param  list<literal-string>  $types */
    private function allowTypes(array $types): void
    {
        DB::statement('ALTER TABLE financial_transactions DROP CONSTRAINT ck_fin_tx_transaction_type');
        DB::statement('ALTER TABLE financial_transactions ADD CONSTRAINT ck_fin_tx_transaction_type CHECK (transaction_type IN (\''.implode("','", $types).'\'))');
    }
};
