<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ledger posts by itself (Phase 9F, design V7.76; owner, 2027-01-01).
 *
 * - settle_ledger() posts a source that stands and reverses the journal of one
 *   that no longer does, as ledger_entry() says. Triggers call it at COMMIT for
 *   every bill, credit note, payment, allocation, refund and write-off, so no
 *   code can forget it, and what came and went in one transaction is not posted.
 * - ledger_gaps() lists what is not as it should be; a month is not closed while
 *   it lists anything. Everything from before this migration is posted by it.
 * - A journal is of the building of its source, also once the access of the
 *   organization to that building has ended.
 * - A bill that cannot be posted (a tax line has no account) is not issued.
 */
return new class extends Migration
{
    /** Table => [trigger, source type, when]. */
    private const array SOURCES = [
        ['invoices', 'trg_invoices_ledger', 'invoice', "NEW.status IN ('issued', 'written_off') OR NEW.is_deleted"],
        ['invoices', 'trg_invoices_write_off_ledger', 'invoice_write_off', "NEW.status = 'written_off'"],
        ['credit_notes', 'trg_credit_notes_ledger', 'credit_note', "NEW.status <> 'pending_approval'"],
        ['payments', 'trg_payments_ledger', 'payment', "NEW.status NOT IN ('initiated', 'pending')"],
        ['payment_allocations', 'trg_payment_allocations_ledger', 'payment_allocation', 'TRUE'],
        ['refunds', 'trg_refunds_ledger', 'refund', "NEW.status NOT IN ('requested', 'approved')"],
    ];

    /** What the posting of earlier sources reads and writes. */
    private const array FORCED = ['organizations', 'buildings', 'invoices', 'invoice_lines', 'credit_notes', 'payments', 'payment_allocations', 'refunds',
        'financial_accounts', 'financial_journals', 'financial_journal_lines', 'financial_transactions', 'ledger_closings'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- A ULID, as the application gives its rows.
            CREATE OR REPLACE FUNCTION new_public_id() RETURNS TEXT LANGUAGE sql VOLATILE AS $$
              WITH bits AS MATERIALIZED (SELECT floor(extract(epoch FROM clock_timestamp()) * 1000)::BIGINT AS ms, uuid_send(gen_random_uuid()) AS noise)
              SELECT string_agg(substr('0123456789abcdefghjkmnpqrstvwxyz', 1 + CASE WHEN n < 10 THEN ((b.ms >> (5 * (9 - n))) & 31)::INT ELSE get_byte(b.noise, n - 10) & 31 END, 1), '' ORDER BY n)
                FROM bits b, generate_series(0, 25) n
            $$;

            CREATE OR REPLACE FUNCTION settle_ledger(p_source_type TEXT, p_source_id BIGINT) RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE head RECORD; posted RECORD; zone TEXT; debits NUMERIC(14,2); credits NUMERIC(14,2); journal BIGINT; number TEXT := p_source_type || '-' || p_source_id;
            BEGIN
              SELECT * INTO head FROM ledger_entry(p_source_type, p_source_id) LIMIT 1;
              SELECT j.* INTO posted FROM financial_journals j WHERE j.source_type = p_source_type AND j.source_id = p_source_id AND j.status = 'posted' AND NOT j.is_deleted;
              IF (head.organization_id IS NULL) = (posted.id IS NULL) THEN
                RETURN;
              END IF;
              -- The day is taken while no month can be closed.
              PERFORM pg_advisory_xact_lock_shared(hashtextextended('ledger:' || COALESCE(head.organization_id, posted.organization_id), 0));
              SELECT b.timezone INTO zone FROM buildings b WHERE b.id = COALESCE(head.building_id, posted.building_id);
              -- A journal is checked when it is whole, also where constraints are immediate.
              SET CONSTRAINTS ct_journal_balance_on_header, ct_journal_balance_on_lines, ct_posted_journal_requires_transaction, ct_transaction_journal_exists_once, ct_reversal_mirrors_original DEFERRED;

              IF posted.id IS NULL THEN
                SELECT sum(e.debit), sum(e.credit) INTO debits, credits FROM ledger_entry(p_source_type, p_source_id) e;
                IF debits <> credits THEN
                  RAISE EXCEPTION '% % has % of debit and % of credit in the books', p_source_type, p_source_id, debits, credits USING HINT = 'A tax line has no account.';
                END IF;
                PERFORM open_ledger_accounts(head.organization_id);
                INSERT INTO financial_journals(organization_id, building_id, journal_no, journal_date, currency, source_type, source_id)
                VALUES (head.organization_id, head.building_id, number, ledger_day(head.organization_id, head.occurred_on), head.currency, p_source_type, p_source_id)
                RETURNING id INTO journal;
                INSERT INTO financial_journal_lines(journal_id, organization_id, account_id, debit, credit, building_id, customer_id, invoice_id)
                SELECT journal, e.organization_id, a.id, e.debit, e.credit, e.building_id, e.customer_id, e.invoice_id
                  FROM ledger_entry(p_source_type, p_source_id) e JOIN financial_accounts a ON a.organization_id = e.organization_id AND a.purpose = e.purpose;
                UPDATE financial_journals SET status = 'posted', posted_at = now(), posted_by = app_current_user_id() WHERE id = journal;
                INSERT INTO financial_transactions(public_id, transaction_no, organization_id, building_id, customer_id, invoice_id, payment_id, journal_id, transaction_type, direction, amount, currency, source_type, source_id, occurred_at)
                VALUES (new_public_id(), number, head.organization_id, head.building_id, head.customer_id, head.invoice_id, head.payment_id, journal, head.transaction_type, 'debit', debits, head.currency,
                        p_source_type, p_source_id, head.occurred_on::TIMESTAMP AT TIME ZONE zone);
                SET CONSTRAINTS ct_journal_balance_on_header, ct_journal_balance_on_lines, ct_posted_journal_requires_transaction, ct_transaction_journal_exists_once, ct_reversal_mirrors_original IMMEDIATE;
                RETURN;
              END IF;

              IF EXISTS (SELECT 1 FROM financial_journals r WHERE r.reversal_of_journal_id = posted.id) THEN
                RETURN;
              END IF;
              number := number || '-reversed';
              INSERT INTO financial_journals(organization_id, building_id, journal_no, journal_date, currency, source_type, source_id, reversal_of_journal_id)
              VALUES (posted.organization_id, posted.building_id, number, ledger_day(posted.organization_id, (now() AT TIME ZONE zone)::DATE), posted.currency, 'journal_reversal', posted.id, posted.id)
              RETURNING id INTO journal;
              INSERT INTO financial_journal_lines(journal_id, organization_id, account_id, debit, credit, building_id, customer_id, invoice_id)
              SELECT journal, l.organization_id, l.account_id, l.credit, l.debit, l.building_id, l.customer_id, l.invoice_id
                FROM financial_journal_lines l WHERE l.journal_id = posted.id AND NOT l.is_deleted;
              UPDATE financial_journals SET status = 'posted', posted_at = now(), posted_by = app_current_user_id() WHERE id = journal;
              INSERT INTO financial_transactions(public_id, transaction_no, organization_id, building_id, customer_id, invoice_id, payment_id, journal_id, transaction_type, direction, amount, currency, source_type, source_id, reversal_of_transaction_id)
              SELECT new_public_id(), number, t.organization_id, t.building_id, t.customer_id, t.invoice_id, t.payment_id, journal, 'reversal', 'credit', t.amount, t.currency, 'journal_reversal', posted.id, t.id
                FROM financial_transactions t WHERE t.journal_id = posted.id AND NOT t.is_deleted;
              SET CONSTRAINTS ct_journal_balance_on_header, ct_journal_balance_on_lines, ct_posted_journal_requires_transaction, ct_transaction_journal_exists_once, ct_reversal_mirrors_original IMMEDIATE;
            END; $$;

            -- As the one who wrote the source, who may write its journal too.
            CREATE OR REPLACE FUNCTION settle_ledger_of_source() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              PERFORM settle_ledger(TG_ARGV[0], NEW.id);
              RETURN NULL;
            END; $$;

            -- Sources that stand without a journal, and journals whose source no longer stands.
            CREATE OR REPLACE FUNCTION ledger_gaps(p_organization_id BIGINT) RETURNS TABLE(source_type TEXT, source_id BIGINT, occurred_on DATE, gap TEXT) LANGUAGE sql STABLE AS $$
              WITH sources(source_type, source_id) AS (
                SELECT k.source_type, i.id FROM invoices i CROSS JOIN (VALUES ('invoice'), ('invoice_write_off')) k(source_type)
                 WHERE i.gas_vendor_organization_id = p_organization_id AND (k.source_type = 'invoice' OR i.status = 'written_off')
                UNION ALL SELECT 'credit_note', n.id FROM credit_notes n JOIN invoices i ON i.id = n.invoice_id WHERE i.gas_vendor_organization_id = p_organization_id
                UNION ALL SELECT 'payment', p.id FROM payments p WHERE p.payee_organization_id = p_organization_id
                UNION ALL SELECT 'payment_allocation', a.id FROM payment_allocations a JOIN payments p ON p.id = a.payment_id WHERE p.payee_organization_id = p_organization_id
                UNION ALL SELECT 'refund', r.id FROM refunds r JOIN payments p ON p.id = r.payment_id WHERE p.payee_organization_id = p_organization_id
              ), standing AS (
                SELECT j.source_type::TEXT, j.source_id, j.journal_date FROM financial_journals j
                 WHERE j.organization_id = p_organization_id AND j.status = 'posted' AND NOT j.is_deleted
                   AND NOT EXISTS (SELECT 1 FROM financial_journals r WHERE r.reversal_of_journal_id = j.id)
              )
              SELECT s.source_type, s.source_id, e.occurred_on, 'not_posted' FROM sources s CROSS JOIN LATERAL (SELECT min(x.occurred_on) AS occurred_on FROM ledger_entry(s.source_type, s.source_id) x) e
               WHERE e.occurred_on IS NOT NULL AND (s.source_type, s.source_id) NOT IN (SELECT t.source_type, t.source_id FROM standing t)
              UNION ALL
              SELECT t.source_type, t.source_id, t.journal_date, 'not_reversed' FROM standing t
               WHERE t.source_type IN ('invoice', 'invoice_write_off', 'credit_note', 'payment', 'payment_allocation', 'refund')
                 AND NOT EXISTS (SELECT 1 FROM ledger_entry(t.source_type, t.source_id))
            $$;
            REVOKE EXECUTE ON FUNCTION new_public_id(), settle_ledger(TEXT, BIGINT), settle_ledger_of_source(), ledger_gaps(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION new_public_id(), settle_ledger(TEXT, BIGINT), settle_ledger_of_source(), ledger_gaps(BIGINT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;
            SQL);
        $this->buildingOfLedger(<<<'SQL'
              IF TG_TABLE_NAME = 'financial_journals' THEN
                IF EXISTS (SELECT 1 FROM ledger_entry(NEW.source_type, NEW.source_id) e WHERE e.organization_id = NEW.organization_id AND e.building_id = NEW.building_id)
                   OR EXISTS (SELECT 1 FROM financial_journals j WHERE j.id = NEW.reversal_of_journal_id AND j.organization_id = NEW.organization_id AND j.building_id = NEW.building_id) THEN
                  RETURN NEW;
                END IF;
              END IF;

            SQL);
        $this->closing(<<<'SQL'
              SELECT count(*), min(g.source_type || ' ' || g.source_id) INTO missing, example FROM ledger_gaps(NEW.organization_id) g;
              IF missing > 0 THEN
                RAISE EXCEPTION 'Month % is not closed: % entries are not in the books, as %', to_char(NEW.month, 'YYYY-MM'), missing, example USING HINT = 'ledger_gaps() lists them, settle_ledger() posts them.';
              END IF;
            SQL);
        foreach (self::SOURCES as [$table, $trigger, $type, $when]) {
            DB::unprepared("CREATE CONSTRAINT TRIGGER {$trigger} AFTER INSERT OR UPDATE OF status, is_deleted ON {$table}
                DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN ({$when}) EXECUTE FUNCTION settle_ledger_of_source('{$type}')");
        }

        // The owner of the tables sees no row while row security is forced on it.
        foreach (self::FORCED as $table) {
            DB::unprepared("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
        }
        DB::unprepared(<<<'SQL'
            DO $$
            DECLARE g RECORD;
            BEGIN
              FOR g IN SELECT x.* FROM organizations o CROSS JOIN LATERAL ledger_gaps(o.id) x ORDER BY x.occurred_on, x.source_type, x.source_id LOOP
                PERFORM settle_ledger(g.source_type, g.source_id);
              END LOOP;
            END; $$;
            SET CONSTRAINTS ALL IMMEDIATE;
            SET CONSTRAINTS ALL DEFERRED;
            SQL);
        foreach (self::FORCED as $table) {
            DB::unprepared("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
        }
    }

    /** What was posted stays: a posted journal is not removed. */
    public function down(): void
    {
        foreach (self::SOURCES as [$table, $trigger]) {
            DB::unprepared("DROP TRIGGER {$trigger} ON {$table}");
        }
        $this->closing('');
        $this->buildingOfLedger('');
        DB::unprepared('DROP FUNCTION ledger_gaps(BIGINT), settle_ledger_of_source(), settle_ledger(TEXT, BIGINT), new_public_id()');
    }

    /** @param  literal-string  $own */
    private function buildingOfLedger(string $own): void
    {
        $own = $own === '' ? '' : "{$own}\n";
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION validate_ledger_building() RETURNS TRIGGER LANGUAGE plpgsql AS \$\$
            DECLARE journal_building BIGINT;
            BEGIN
            {$own}  IF TG_TABLE_NAME = 'financial_journal_lines' THEN
                SELECT building_id INTO journal_building FROM financial_journals WHERE id = NEW.journal_id;
                IF journal_building IS NOT NULL AND NEW.building_id IS DISTINCT FROM journal_building THEN
                  RAISE EXCEPTION 'Journal line of building % belongs to journal % of building %',
                    NEW.building_id, NEW.journal_id, journal_building;
                END IF;
              ELSIF NEW.building_id IS NOT NULL AND NOT organization_can_access_building(NEW.organization_id, NEW.building_id) THEN
                RAISE EXCEPTION '% of organization % cannot use building %, which it has no access to',
                  TG_TABLE_NAME, NEW.organization_id, NEW.building_id;
              END IF;
              RETURN NEW;
            END; \$\$;
            SELECT adopt_integrity_check('validate_ledger_building()');
            SQL);
    }

    /** @param  literal-string  $check */
    private function closing(string $check): void
    {
        $variables = $check === '' ? '' : ' missing BIGINT; example TEXT;';
        $check = $check === '' ? '' : "{$check}\n";
        DB::unprepared(<<<SQL
            CREATE OR REPLACE FUNCTION validate_ledger_closing() RETURNS TRIGGER LANGUAGE plpgsql AS \$\$
            DECLARE latest DATE;{$variables}
            BEGIN
              PERFORM pg_advisory_xact_lock(hashtextextended('ledger:' || NEW.organization_id, 0));
              IF (NEW.month + interval '1 month')::DATE > (now() AT TIME ZONE 'UTC')::DATE THEN
                RAISE EXCEPTION 'Month % is not over yet', to_char(NEW.month, 'YYYY-MM');
              END IF;
              SELECT max(month) INTO latest FROM ledger_closings WHERE organization_id = NEW.organization_id AND NOT is_deleted;
              IF NEW.month <> (latest + interval '1 month')::DATE THEN
                RAISE EXCEPTION 'The next month to close is %, not %', to_char(latest + interval '1 month', 'YYYY-MM'), to_char(NEW.month, 'YYYY-MM');
              END IF;
            {$check}  RETURN NEW;
            END; \$\$;
            SELECT adopt_integrity_check('validate_ledger_closing()');
            SQL);
    }
};
