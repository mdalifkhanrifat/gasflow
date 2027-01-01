<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Back-dated prices on bills that are already out (Phase 8C-3a, design
 * V7.65). Measured before (doc/plan/probe-8c3.php): a rate from inside an
 * issued month was approved without a word, a bill in review was approved at
 * the rate of before, anybody in a building wrote a retro adjustment with an
 * amount of their own, and one change was charged twice.
 *
 * - issued_price_differences() is the one source of what an issued gas line
 *   costs at the rates of today, against what it was billed and corrected by
 *   so far; the percentage charges of its bill follow it. Nothing is written
 *   for it: a row of tariff_retro_adjustments is a decision (pending: goes on
 *   the next bill; applied; waived), and must say exactly that difference.
 *   What was waived comes back only when the difference has changed.
 * - Who collects the bill decides (tariff.retro, the organization admin).
 * - It is settled once: by its own line on a bill of the same customer that
 *   is out, or by an approved credit note of exactly its amount.
 * - A bill leaves draft only at the rates of its days, and with each retro
 *   line backed by its pending adjustment.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'organization.admin' AND p.code = 'tariff.retro';

            DROP POLICY tenant_scope_tariff_retro_adjustments ON tariff_retro_adjustments;
            CREATE POLICY tenant_scope_tariff_retro_adjustments ON tariff_retro_adjustments
              USING (EXISTS (SELECT 1 FROM invoice_lines l WHERE l.id = tariff_retro_adjustments.original_invoice_line_id))
              WITH CHECK (EXISTS (SELECT 1 FROM invoice_lines l WHERE l.id = tariff_retro_adjustments.original_invoice_line_id
                                   AND invoice_payee_organization_id(l.invoice_id) = app_current_organization_id()));

            -- The same change twice is refused by its amount: after the first there is no difference left.
            ALTER TABLE tariff_retro_adjustments
              ADD COLUMN charge_difference NUMERIC(14,2) NOT NULL DEFAULT 0,
              DROP CONSTRAINT uq_tariff_retro_adjustment_line_version;
            CREATE INDEX idx_tariff_retro_adjustments_line ON tariff_retro_adjustments(original_invoice_line_id);
            CREATE UNIQUE INDEX uq_tariff_retro_adjustment_settlement_line
              ON tariff_retro_adjustments(adjustment_invoice_line_id) WHERE status <> 'waived';
            CREATE UNIQUE INDEX uq_tariff_retro_adjustment_credit_note
              ON tariff_retro_adjustments(credit_note_id) WHERE status <> 'waived';

            -- Issued gas lines that cost something else at the rates of today (one line, or all of the building).
            -- Days without a rate, or with one for another unit, are not priced again until they have one.
            CREATE OR REPLACE FUNCTION issued_price_differences(p_building_id BIGINT, p_line_id BIGINT DEFAULT NULL, p_except_id BIGINT DEFAULT NULL)
            RETURNS TABLE(invoice_line_id BIGINT, invoice_id BIGINT, tariff_version_id BIGINT, segment_from DATE, segment_to DATE,
                          quantity NUMERIC, billed_amount NUMERIC, recalculated_amount NUMERIC, difference NUMERIC, charge_difference NUMERIC)
            LANGUAGE plpgsql STABLE AS $$
            DECLARE line RECORD; rates RECORD; now_costs NUMERIC;
            BEGIN
              FOR line IN
                SELECT l.id, l.invoice_id AS bill_id, l.segment_from AS first_day, l.segment_to AS last_day, l.quantity AS used, l.unit AS counted_in,
                       l.tariff_version_id AS version_id, t.tariff_code, t.customer_category, a.meter_id,
                       CASE s.split_method WHEN 'days' THEN 'days' ELSE 'auto' END AS split, l.line_total + done.amount AS so_far
                  FROM invoices i
                  JOIN invoice_lines l ON l.invoice_id = i.id AND l.line_type = 'gas_charge' AND NOT l.is_deleted
                  JOIN tariff_versions t ON t.id = l.tariff_version_id
                  JOIN billing_cycles c ON c.id = i.billing_cycle_id
                  JOIN building_billing_settings s ON s.id = c.billing_setting_id
                  LEFT JOIN meter_assignments a ON a.id = i.meter_assignment_id
                  CROSS JOIN LATERAL (
                    SELECT COALESCE(sum(d.difference), 0) AS amount, count(*) AS times FROM tariff_retro_adjustments d
                     WHERE d.original_invoice_line_id = l.id AND d.status <> 'waived' AND d.id IS DISTINCT FROM p_except_id) done
                 WHERE i.building_id = p_building_id AND i.status = ANY (invoice_issued_statuses())
                   AND (p_line_id IS NULL OR l.id = p_line_id)
                   AND (done.times > 0 OR EXISTS (
                         SELECT 1 FROM tariff_versions v
                          WHERE v.building_vendor_assignment_id = t.building_vendor_assignment_id AND v.tariff_code = t.tariff_code
                            AND v.id <> t.id AND v.status IN ('approved', 'active')
                            AND v.effective_from <= l.segment_to AND COALESCE(v.effective_to, 'infinity') >= l.segment_from))
                 ORDER BY l.id
              LOOP
                SELECT bool_or(r.tariff_version_id IS NULL OR r.unit <> line.counted_in) AS unpriced,
                       (array_agg(r.tariff_version_id ORDER BY r.segment_from DESC) FILTER (WHERE r.tariff_version_id <> line.version_id))[1] AS newer_id
                  INTO rates
                  FROM tariff_rate_segments(p_building_id, line.tariff_code, line.customer_category, line.first_day, line.last_day) r;
                CONTINUE WHEN rates.unpriced;
                SELECT sum(m.amount) INTO now_costs
                  FROM metered_charge_segments(p_building_id, line.tariff_code, line.customer_category, line.first_day, line.last_day,
                                               line.used, line.counted_in, line.meter_id, line.split) m;
                CONTINUE WHEN now_costs = line.so_far OR EXISTS (
                  SELECT 1 FROM tariff_retro_adjustments d
                   WHERE d.original_invoice_line_id = line.id AND d.status = 'waived' AND d.id IS DISTINCT FROM p_except_id
                     AND d.billed_amount = line.so_far AND d.recalculated_amount = now_costs);

                invoice_line_id := line.id; invoice_id := line.bill_id; tariff_version_id := COALESCE(rates.newer_id, line.version_id);
                segment_from := line.first_day; segment_to := line.last_day; quantity := line.used;
                billed_amount := line.so_far; recalculated_amount := now_costs; difference := now_costs - line.so_far;
                SELECT COALESCE(sum(round((now_costs - line.so_far) * (p.calculation_snapshot ->> 'amount')::NUMERIC / 100, 2)), 0) INTO charge_difference
                  FROM invoice_lines p
                 WHERE p.invoice_id = line.bill_id AND p.line_type = 'service_charge' AND NOT p.is_deleted
                   AND p.calculation_snapshot ->> 'calculation_type' = 'percentage';
                RETURN NEXT;
              END LOOP;
            END; $$;

            -- Whether the gas lines of a bill are at the rates in force on their days.
            CREATE OR REPLACE FUNCTION invoice_rates_stand(p_invoice_id BIGINT) RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT NOT EXISTS (
                SELECT 1 FROM invoices i
                  JOIN invoice_lines l ON l.invoice_id = i.id AND l.line_type = 'gas_charge' AND NOT l.is_deleted
                  JOIN tariff_versions t ON t.id = l.tariff_version_id
                  CROSS JOIN LATERAL tariff_rate_segments(i.building_id, t.tariff_code, t.customer_category, l.segment_from, l.segment_to) r
                 WHERE i.id = p_invoice_id AND r.tariff_version_id IS DISTINCT FROM l.tariff_version_id)
            $$;
            REVOKE EXECUTE ON FUNCTION issued_price_differences(BIGINT, BIGINT, BIGINT), invoice_rates_stand(BIGINT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION issued_price_differences(BIGINT, BIGINT, BIGINT), invoice_rates_stand(BIGINT)
              TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION validate_retro_difference() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE found_now RECORD; settled_by RECORD; old_bill TEXT;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              IF TG_OP = 'INSERT' OR (NEW.original_invoice_line_id, NEW.tariff_version_id, NEW.segment_from, NEW.segment_to, NEW.quantity, NEW.billed_amount,
                                      NEW.recalculated_amount, NEW.charge_difference)
                 IS DISTINCT FROM (OLD.original_invoice_line_id, OLD.tariff_version_id, OLD.segment_from, OLD.segment_to, OLD.quantity, OLD.billed_amount,
                                   OLD.recalculated_amount, OLD.charge_difference) THEN
                -- One decision at a time in a building, so two cannot settle the same difference.
                PERFORM lock_billing_timeline(NEW.building_id);
                SELECT * INTO found_now FROM issued_price_differences(NEW.building_id, NEW.original_invoice_line_id, NEW.id);
                IF NOT FOUND THEN
                  RAISE EXCEPTION 'Line % has no price difference left to settle', NEW.original_invoice_line_id;
                END IF;
                IF (NEW.tariff_version_id, NEW.segment_from, NEW.segment_to, NEW.quantity, NEW.billed_amount, NEW.recalculated_amount, NEW.charge_difference)
                   IS DISTINCT FROM (found_now.tariff_version_id, found_now.segment_from, found_now.segment_to, found_now.quantity, found_now.billed_amount,
                                     found_now.recalculated_amount, found_now.charge_difference) THEN
                  RAISE EXCEPTION 'Line %: % of gas was billed at % and costs % at tariff version %, and its percentage charges differ by %',
                    NEW.original_invoice_line_id, found_now.quantity, found_now.billed_amount, found_now.recalculated_amount,
                    found_now.tariff_version_id, found_now.charge_difference
                    USING HINT = 'Take the amounts from issued_price_differences().';
                END IF;
              END IF;

              -- Once its line is on a bill that left draft, only that bill settles it.
              IF TG_OP = 'UPDATE' AND OLD.adjustment_invoice_line_id IS NOT NULL
                 AND (NEW.status = 'waived' OR NEW.adjustment_invoice_line_id IS DISTINCT FROM OLD.adjustment_invoice_line_id) THEN
                SELECT i.invoice_no INTO old_bill FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id
                 WHERE l.id = OLD.adjustment_invoice_line_id AND i.status NOT IN ('draft', 'void');
                IF FOUND THEN
                  RAISE EXCEPTION 'The price difference of line % is on invoice %', NEW.original_invoice_line_id, old_bill;
                END IF;
              END IF;

              IF NEW.status <> 'waived' AND NEW.adjustment_invoice_line_id IS NOT NULL THEN
                SELECT l.line_total AS amount, i.status INTO settled_by
                  FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id WHERE l.id = NEW.adjustment_invoice_line_id;
                IF settled_by.amount <> NEW.difference + NEW.charge_difference THEN
                  RAISE EXCEPTION 'Retro line % is %, the price difference is %', NEW.adjustment_invoice_line_id, settled_by.amount,
                    NEW.difference + NEW.charge_difference;
                END IF;
                IF NEW.status = 'applied' AND NOT settled_by.status = ANY (invoice_issued_statuses()) THEN
                  RAISE EXCEPTION 'A price difference is applied once the bill it is on is issued, not while it is %', settled_by.status;
                END IF;
              ELSIF NEW.status <> 'waived' AND NEW.credit_note_id IS NOT NULL THEN
                SELECT n.amount, n.status INTO settled_by FROM credit_notes n WHERE n.id = NEW.credit_note_id;
                IF settled_by.amount <> -(NEW.difference + NEW.charge_difference) THEN
                  RAISE EXCEPTION 'Credit note % is %, the price difference is %', NEW.credit_note_id, settled_by.amount,
                    NEW.difference + NEW.charge_difference;
                END IF;
                IF NEW.status = 'applied' AND settled_by.status NOT IN ('approved', 'applied') THEN
                  RAISE EXCEPTION 'A price difference is applied by an approved credit note, not one that is %', settled_by.status;
                END IF;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_retro_difference()');
            CREATE TRIGGER trg_validate_tariff_retro_difference
              BEFORE INSERT OR UPDATE ON tariff_retro_adjustments FOR EACH ROW EXECUTE FUNCTION validate_retro_difference();

            CREATE OR REPLACE FUNCTION validate_invoice_prices() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE loose BIGINT;
            BEGIN
              IF lifecycle_override_active() OR OLD.status <> 'draft' OR NEW.status IN ('draft', 'void') THEN
                RETURN NEW;
              END IF;
              -- A rate is approved under the same lock.
              PERFORM lock_billing_timeline(NEW.building_id);
              IF NOT invoice_rates_stand(NEW.id) THEN
                RAISE EXCEPTION 'Invoice % is not at the rates of its days any more', NEW.invoice_no USING HINT = 'Calculate the bills again.';
              END IF;
              SELECT l.id INTO loose FROM invoice_lines l
                JOIN invoice_lines corrected ON corrected.id = l.adjusts_invoice_line_id
                JOIN invoices billed ON billed.id = corrected.invoice_id
               WHERE l.invoice_id = NEW.id AND l.line_type = 'retro_adjustment' AND NOT l.is_deleted
                 AND (billed.customer_id <> NEW.customer_id OR NOT EXISTS (
                       SELECT 1 FROM tariff_retro_adjustments d WHERE d.adjustment_invoice_line_id = l.id AND d.status = 'pending'))
               LIMIT 1;
              IF FOUND THEN
                RAISE EXCEPTION 'Retro line % of invoice % has no pending price difference of this customer behind it', loose, NEW.invoice_no;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_invoice_prices()');
            CREATE TRIGGER trg_validate_invoice_zz_prices
              BEFORE UPDATE OF status ON invoices FOR EACH ROW EXECUTE FUNCTION validate_invoice_prices();

            -- At COMMIT: what an issued bill charges for a price difference is applied.
            CREATE OR REPLACE FUNCTION check_retro_lines_applied() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NOT lifecycle_override_active() AND EXISTS (
                SELECT 1 FROM tariff_retro_adjustments d JOIN invoice_lines l ON l.id = d.adjustment_invoice_line_id
                 WHERE l.invoice_id = NEW.id AND d.status = 'pending') THEN
                RAISE EXCEPTION 'Invoice % is issued, but a price difference on it is not applied', NEW.invoice_no;
              END IF;
              RETURN NULL;
            END; $$;
            SELECT adopt_integrity_check('check_retro_lines_applied()');
            CREATE CONSTRAINT TRIGGER trg_invoices_retro_lines_applied AFTER UPDATE OF status ON invoices
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.status = 'issued' AND OLD.status = 'approved')
              EXECUTE FUNCTION check_retro_lines_applied();
            SQL);

        // Deciding is the admin's; who calculates the next bill only ties the pending one to its line.
        LifecycleSchema::requirePermission('tariff_retro_adjustments', 'tariff.retro', ['INSERT'], 'building_id', first: true);
        LifecycleSchema::requirePermission('tariff_retro_adjustments', 'billing.manage', ['UPDATE'], 'building_id', first: true);
        LifecycleSchema::requireFeature('tariff_retro_adjustments', 'module.billing', ['INSERT', 'UPDATE']);
        LifecycleSchema::freezeColumns('tariff_retro_adjustments',
            ['building_id', 'tariff_version_id', 'original_invoice_line_id', 'segment_from', 'segment_to', 'quantity',
                'billed_amount', 'recalculated_amount', 'difference', 'charge_difference', 'adjustment_invoice_line_id', 'credit_note_id'],
            editableStatuses: ['pending'], name: 'decided');
        LifecycleSchema::requireChildrenStatus('credit_notes', child: 'tariff_retro_adjustments', foreignKey: 'credit_note_id',
            whenStatuses: ['void'], childStatuses: ['pending', 'waived'], name: 'retro');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_credit_notes_children_retro ON credit_notes;
            DROP TRIGGER IF EXISTS trg_tariff_retro_adjustments_feature_module_billing ON tariff_retro_adjustments;
            DROP TRIGGER IF EXISTS trg_tariff_retro_adjustments_0_perm_billing_manage ON tariff_retro_adjustments;
            DROP TRIGGER IF EXISTS trg_tariff_retro_adjustments_0_perm_tariff_retro ON tariff_retro_adjustments;
            DROP TRIGGER IF EXISTS trg_invoices_retro_lines_applied ON invoices;
            DROP FUNCTION IF EXISTS check_retro_lines_applied();
            DROP TRIGGER IF EXISTS trg_validate_invoice_zz_prices ON invoices;
            DROP FUNCTION IF EXISTS validate_invoice_prices();
            DROP TRIGGER IF EXISTS trg_validate_tariff_retro_difference ON tariff_retro_adjustments;
            DROP FUNCTION IF EXISTS validate_retro_difference();
            DROP FUNCTION IF EXISTS invoice_rates_stand(BIGINT);
            DROP FUNCTION IF EXISTS issued_price_differences(BIGINT, BIGINT, BIGINT);
            SQL);

        LifecycleSchema::freezeColumns('tariff_retro_adjustments',
            ['building_id', 'tariff_version_id', 'original_invoice_line_id', 'segment_from', 'segment_to', 'quantity',
                'billed_amount', 'recalculated_amount', 'difference', 'adjustment_invoice_line_id', 'credit_note_id'],
            editableStatuses: ['pending'], name: 'decided');

        DB::unprepared(<<<'SQL'
            DROP INDEX uq_tariff_retro_adjustment_credit_note;
            DROP INDEX uq_tariff_retro_adjustment_settlement_line;
            DROP INDEX idx_tariff_retro_adjustments_line;
            ALTER TABLE tariff_retro_adjustments
              DROP COLUMN charge_difference,
              ADD CONSTRAINT uq_tariff_retro_adjustment_line_version UNIQUE (original_invoice_line_id, tariff_version_id);

            DROP POLICY tenant_scope_tariff_retro_adjustments ON tariff_retro_adjustments;
            CREATE POLICY tenant_scope_tariff_retro_adjustments ON tariff_retro_adjustments
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_retro_adjustments.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_retro_adjustments.building_id));

            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'tariff.retro');
            SQL);
    }
};
