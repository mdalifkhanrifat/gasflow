<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A missed month at its own rates and vendors (design V7.70; owner,
 * 2027-01-01). A meter not read in a month is billed for both months with the
 * next one. All of that use was priced from the first day of the billed
 * month, and a vendor that left within the missed month billed none of it.
 *
 * - The gas lines of a bill begin on the day its use began (gas_billed_from()),
 *   each day at its own rate and vendor; the days before the billed month have
 *   lines of their own (billed_charge_segments()).
 * - A vendor that supplied only such days bills them in a cycle of its own of
 *   the month in which the meter was read (vendor_has_days_to_bill()).
 * - Days before the first vendor or rate are still priced with the first one.
 * - The days of those lines are billed days: no vendor or gas changes on them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- The first day on the gas lines of a use that began on p_since, in a bill from p_first_day. Days before the
            -- building's first vendor or rate have no price, so the first line takes their use; after another vendor they stay a gap.
            CREATE OR REPLACE FUNCTION gas_billed_from(p_building_id BIGINT, p_tariff_code TEXT, p_since DATE, p_first_day DATE)
            RETURNS DATE LANGUAGE sql STABLE AS $$
              WITH before AS (
                SELECT s.* FROM tariff_rate_segments(p_building_id, p_tariff_code, NULL, p_since, p_first_day - 1) s WHERE p_since < p_first_day
              ), first_vendor AS (
                SELECT s.building_vendor_assignment_id AS id FROM tariff_rate_segments(p_building_id, p_tariff_code, NULL, p_first_day, p_first_day) s
              )
              SELECT CASE
                WHEN p_since IS NULL OR p_since >= p_first_day THEN p_first_day
                WHEN EXISTS (SELECT 1 FROM before b, first_vendor f WHERE b.building_vendor_assignment_id IS NOT NULL AND b.building_vendor_assignment_id IS DISTINCT FROM f.id) THEN p_since
                ELSE COALESCE((
                  SELECT max(b.segment_to) + 1 FROM before b
                   WHERE b.tariff_version_id IS NULL
                     AND NOT EXISTS (SELECT 1 FROM before earlier WHERE earlier.tariff_version_id IS NOT NULL AND earlier.segment_from < b.segment_from)), p_since)
              END
            $$;

            -- used_charge_segments() with the days before p_first_day on lines of their own, shared by days within a rate.
            CREATE OR REPLACE FUNCTION billed_charge_segments(p_building_id BIGINT, p_tariff_code TEXT, p_customer_category TEXT, p_from DATE, p_to DATE, p_consumption NUMERIC,
                                                   p_unit TEXT, p_meter_id BIGINT, p_since DATE, p_first_day DATE, p_split TEXT DEFAULT 'auto')
            RETURNS TABLE(segment_from DATE, segment_to DATE, building_vendor_assignment_id BIGINT, vendor_organization_id BIGINT, tariff_version_id BIGINT,
                          rate NUMERIC, unit VARCHAR, quantity NUMERIC, amount NUMERIC, split_method TEXT)
            LANGUAGE sql STABLE AS $$
              SELECT part.first_on, part.last_on, s.building_vendor_assignment_id, s.vendor_organization_id, s.tariff_version_id, s.rate, s.unit,
                     part.used, round(part.used * s.rate, 2), CASE WHEN cut.both AND s.split_method = 'single_rate' THEN 'days' ELSE s.split_method END
                FROM used_charge_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to, p_consumption, p_unit, p_meter_id, p_since, p_split) s
                CROSS JOIN LATERAL (SELECT s.segment_from < p_first_day AND s.segment_to >= p_first_day AS both,
                                           CASE WHEN s.segment_from = p_from THEN least(p_since, p_from) ELSE s.segment_from END AS since) cut
                CROSS JOIN LATERAL (SELECT round(s.quantity * (p_first_day - cut.since) / (s.segment_to - cut.since + 1), 6) AS used) earlier
                CROSS JOIN LATERAL (
                  SELECT s.segment_from, s.segment_to, s.quantity WHERE NOT cut.both
                  UNION ALL SELECT s.segment_from, p_first_day - 1, earlier.used WHERE cut.both
                  UNION ALL SELECT p_first_day, s.segment_to, s.quantity - earlier.used WHERE cut.both) part(first_on, last_on, used)
            $$;

            -- Supplied the building in these days, or in a missed month before them that is billed with them.
            CREATE OR REPLACE FUNCTION vendor_has_days_to_bill(p_organization_id BIGINT, p_building_id BIGINT, p_from DATE, p_to DATE)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT CASE WHEN organization_supplied_building(p_organization_id, p_building_id, p_from, p_to) THEN true ELSE EXISTS (
                SELECT 1 FROM billable_meter_use(p_building_id, p_from, p_to) u
                  JOIN meter_occupancy_assignments h ON h.id = u.meter_occupancy_assignment_id
                 WHERE organization_supplied_building(p_organization_id, p_building_id,
                         greatest(h.valid_from, meter_used_since(u.meter_id, u.previous_reading, greatest(h.valid_from, p_from), u.last_day)), u.last_day)) END
            $$;

            REVOKE EXECUTE ON FUNCTION gas_billed_from(BIGINT, TEXT, DATE, DATE), vendor_has_days_to_bill(BIGINT, BIGINT, DATE, DATE),
              billed_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, DATE, TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION gas_billed_from(BIGINT, TEXT, DATE, DATE), vendor_has_days_to_bill(BIGINT, BIGINT, DATE, DATE),
              billed_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, DATE, TEXT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;
            SQL);
        DB::unprepared($this->cyclePolicy('vendor_has_days_to_bill'));
        DB::unprepared($this->invoiceUse(<<<'SQL'

                -- Nor did another vendor supply days of a missed month before them.
                AND NOT EXISTS (
                  SELECT 1 FROM building_vendor_assignments v JOIN meter_assignments a ON a.id = NEW.meter_assignment_id
                   WHERE v.building_id = NEW.building_id AND v.id <> NEW.building_vendor_assignment_id AND v.assignment_type = 'gas_vendor'
                     AND v.status IN ('active', 'ended') AND NOT v.is_deleted AND v.valid_from < greatest(handover.valid_from, cycle.starts_on)
                     AND COALESCE(v.valid_to, 'infinity') >= greatest(handover.valid_from,
                           meter_used_since(a.meter_id, used.previous_reading, greatest(handover.valid_from, cycle.starts_on), cycle.ends_on)))
            SQL));
        DB::unprepared($this->lineTariff(<<<'SQL'
            NEW.segment_from < invoice.starts_on AND NEW.segment_from < COALESCE((
                   SELECT greatest(h.valid_from, meter_used_since(a.meter_id, i.previous_reading, greatest(h.valid_from, invoice.starts_on), invoice.ends_on))
                     FROM invoices i JOIN meter_assignments a ON a.id = i.meter_assignment_id
                     JOIN meter_occupancy_assignments h ON h.id = i.meter_occupancy_assignment_id WHERE i.id = NEW.invoice_id), invoice.starts_on)
            SQL));
        DB::unprepared($this->billedDays(<<<'SQL'

              UNION ALL
              -- A missed month billed with the next one.
              SELECT l.segment_from, l.segment_to FROM invoices i JOIN invoice_lines l ON l.invoice_id = i.id
               WHERE i.building_id = p_building_id AND i.billing_mode = 'authorized_meter_billing' AND i.status <> 'void' AND NOT i.is_deleted
                 AND l.line_type = 'gas_charge' AND NOT l.is_deleted
                 AND l.segment_to >= p_from AND l.segment_from <= COALESCE(p_to, 'infinity')
            SQL, 'ends_on DESC'));
        DB::unprepared($this->priceDifferences(<<<'SQL'
            CASE WHEN l.segment_from <= greatest(h.valid_from, c.starts_on) THEN (
                         SELECT CASE WHEN gas_billed_from(p_building_id, t.tariff_code, u.since, greatest(h.valid_from, c.starts_on)) = l.segment_from THEN u.since ELSE l.segment_from END
                           FROM (SELECT meter_used_since(a.meter_id, i.previous_reading, greatest(h.valid_from, c.starts_on), c.ends_on) AS since) u)
                       ELSE l.segment_from END
            SQL));
    }

    public function down(): void
    {
        DB::unprepared($this->priceDifferences(<<<'SQL'
            CASE WHEN l.segment_from = greatest(h.valid_from, c.starts_on)
                       THEN meter_used_since(a.meter_id, i.previous_reading, l.segment_from, c.ends_on) ELSE l.segment_from END
            SQL));
        DB::unprepared($this->billedDays('', 'c.ends_on DESC'));
        DB::unprepared($this->lineTariff('NEW.segment_from < invoice.starts_on'));
        DB::unprepared($this->invoiceUse(''));
        DB::unprepared($this->cyclePolicy('organization_supplied_building'));
        DB::unprepared(<<<'SQL'
            DROP FUNCTION vendor_has_days_to_bill(BIGINT, BIGINT, DATE, DATE);
            DROP FUNCTION billed_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, DATE, TEXT);
            DROP FUNCTION gas_billed_from(BIGINT, TEXT, DATE, DATE);
            SQL);
    }

    /**
     * The days a vendor writes a billing cycle for.
     *
     * @param  literal-string  $function
     * @return literal-string
     */
    private function cyclePolicy(string $function): string
    {
        return <<<SQL
            ALTER POLICY tenant_scope_billing_cycles ON billing_cycles WITH CHECK (EXISTS (
              SELECT 1 FROM buildings b
               WHERE b.id = billing_cycles.building_id AND CASE billing_cycles.billing_mode
                 WHEN 'internal_cost_allocation' THEN b.tenant_organization_id = app_current_organization_id()
                 ELSE billing_cycles.vendor_organization_id = app_current_organization_id()
                   AND {$function}(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on) END));
            SQL;
    }

    /**
     * validate_invoice_use() of V7.66; $alone: when a vendor bills all of the use.
     *
     * @param  literal-string  $alone
     * @return literal-string
     */
    private function invoiceUse(string $alone): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION validate_invoice_use()
             RETURNS trigger
             LANGUAGE plpgsql
             SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $$
            DECLARE
              cycle RECORD; handover RECORD; vendor RECORD; used RECORD;
              in_lines NUMERIC; billed NUMERIC; whole BOOLEAN;
            BEGIN
              IF lifecycle_override_active() OR OLD.status <> 'draft' OR NEW.status IN ('draft', 'void') THEN
                RETURN NEW;
              END IF;
              SELECT COALESCE(sum(quantity), 0) INTO in_lines
                FROM invoice_lines WHERE invoice_id = NEW.id AND line_type = 'gas_charge' AND NOT is_deleted;
              IF in_lines <> NEW.consumption THEN
                RAISE EXCEPTION 'Invoice % bills a use of % but its gas lines add up to %', NEW.invoice_no, NEW.consumption, in_lines;
              END IF;
              IF NEW.meter_occupancy_assignment_id IS NULL THEN
                IF NEW.consumption > 0 THEN
                  RAISE EXCEPTION 'Invoice % bills gas without the handover of the meter it was used through', NEW.invoice_no;
                END IF;
                RETURN NEW;
              END IF;

              -- One approval at a time in a building, so two cannot bill the same use.
              PERFORM lock_billing_timeline(NEW.building_id);
              SELECT starts_on, ends_on INTO cycle FROM billing_cycles WHERE id = NEW.billing_cycle_id;
              IF NEW.consumption > 0 AND EXISTS (
                SELECT 1 FROM invoices i JOIN billing_cycles c ON c.id = i.billing_cycle_id
                 WHERE i.meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id AND i.billing_mode <> NEW.billing_mode
                   AND i.status NOT IN ('draft', 'void') AND i.consumption > 0
                   AND c.starts_on <= cycle.ends_on AND c.ends_on >= cycle.starts_on) THEN
                RAISE EXCEPTION 'Invoice %: the use of this meter from % to % is already billed in the other stream',
                  NEW.invoice_no, cycle.starts_on, cycle.ends_on;
              END IF;

              SELECT u.meter_reading_id, u.previous_reading, u.current_reading, u.consumption INTO used
                FROM billable_meter_use(NEW.building_id, cycle.starts_on, cycle.ends_on) u
               WHERE u.meter_assignment_id = NEW.meter_assignment_id
                 AND u.meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id;
            -- Every vendor of these days counts, each in a cycle of its own.
              SELECT COALESCE(sum(i.consumption), 0) INTO billed FROM invoices i JOIN billing_cycles c ON c.id = i.billing_cycle_id
               WHERE i.meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id AND i.billing_mode = NEW.billing_mode
                 AND i.id <> NEW.id AND i.status NOT IN ('draft', 'void')
                 AND c.starts_on <= cycle.ends_on AND c.ends_on >= cycle.starts_on;

              -- A vendor that supplied only some of the days bills a share, never more than what is left.
              SELECT valid_from, valid_to INTO handover FROM meter_occupancy_assignments WHERE id = NEW.meter_occupancy_assignment_id;
              SELECT valid_from, valid_to INTO vendor FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
              whole := vendor.valid_from <= greatest(handover.valid_from, cycle.starts_on)
                AND COALESCE(vendor.valid_to, 'infinity') >= least(COALESCE(handover.valid_to, 'infinity'), cycle.ends_on){$alone};
              IF billed + NEW.consumption > COALESCE(used.consumption, 0)
                 OR (whole AND billed + NEW.consumption < COALESCE(used.consumption, 0)) THEN
                RAISE EXCEPTION 'Invoice % bills a use of %: the meter shows % from % to %, of which % is already billed',
                  NEW.invoice_no, NEW.consumption, COALESCE(used.consumption, 0), cycle.starts_on, cycle.ends_on, billed
                  USING HINT = 'Take the use from billable_meter_use().';
              END IF;
              IF NEW.consumption > 0 THEN
                IF NEW.meter_reading_id IS DISTINCT FROM used.meter_reading_id
                   OR (whole AND (NEW.previous_reading, NEW.current_reading) IS DISTINCT FROM (used.previous_reading, used.current_reading)) THEN
                  RAISE EXCEPTION 'Invoice % names reading % (% to %), but its use comes from reading % (% to %)',
                    NEW.invoice_no, COALESCE(NEW.meter_reading_id::TEXT, 'none'), NEW.previous_reading, NEW.current_reading,
                    COALESCE(used.meter_reading_id::TEXT, 'none'), used.previous_reading, used.current_reading;
                END IF;
                IF NOT EXISTS (SELECT 1 FROM meter_assignments a JOIN meters m ON m.id = a.meter_id
                                WHERE a.id = NEW.meter_assignment_id AND m.measurement_unit = NEW.unit_snapshot) THEN
                  RAISE EXCEPTION 'Invoice % counts in %, its meter does not', NEW.invoice_no, NEW.unit_snapshot;
                END IF;
              END IF;
              RETURN NEW;
            END; $$;
            SQL;
    }

    /**
     * validate_invoice_line_tariff() of V7.62; $tooEarly: before the days a bill may have.
     *
     * @param  literal-string  $tooEarly
     * @return literal-string
     */
    private function lineTariff(string $tooEarly): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION validate_invoice_line_tariff()
             RETURNS trigger
             LANGUAGE plpgsql
             SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $$
            DECLARE invoice RECORD; tariff RECORD;
            BEGIN
              SELECT i.building_vendor_assignment_id, c.starts_on, c.ends_on INTO invoice
                FROM invoices i JOIN billing_cycles c ON c.id = i.billing_cycle_id WHERE i.id = NEW.invoice_id;
              -- A missing invoice or tariff version is reported by its foreign key.
              IF NOT FOUND THEN
                RETURN NEW;
              END IF;
              IF NEW.tariff_version_id IS NOT NULL THEN
                SELECT building_vendor_assignment_id, status, effective_from, effective_to INTO tariff
                  FROM tariff_versions WHERE id = NEW.tariff_version_id;
                IF FOUND THEN
                  IF tariff.building_vendor_assignment_id IS DISTINCT FROM invoice.building_vendor_assignment_id THEN
                    RAISE EXCEPTION 'Tariff version % does not belong to the vendor assignment of invoice %',
                      NEW.tariff_version_id, NEW.invoice_id;
                  END IF;
                  IF tariff.status NOT IN ('approved','active','retired') THEN
                    RAISE EXCEPTION 'Tariff version % is %: only an approved, active or retired rate can price a line',
                      NEW.tariff_version_id, tariff.status;
                  END IF;
                  IF NEW.segment_from < tariff.effective_from
                     OR (tariff.effective_to IS NOT NULL AND NEW.segment_to > tariff.effective_to) THEN
                    RAISE EXCEPTION 'Line days % to % are outside tariff version % (% to %)',
                      NEW.segment_from, NEW.segment_to, NEW.tariff_version_id, tariff.effective_from,
                      COALESCE(tariff.effective_to::text, 'open');
                  END IF;
                END IF;
              END IF;
              IF NEW.line_type = 'gas_charge' AND ({$tooEarly} OR NEW.segment_to > invoice.ends_on) THEN
                RAISE EXCEPTION 'Gas line days % to % are outside the billing cycle (% to %)',
                  NEW.segment_from, NEW.segment_to, invoice.starts_on, invoice.ends_on;
              END IF;
              RETURN NEW;
            END; $$;
            SQL;
    }

    /**
     * vendor_billed_days() of V7.66, with the days of $missed.
     *
     * @param  literal-string  $missed
     * @param  literal-string  $latest
     * @return literal-string
     */
    private function billedDays(string $missed, string $latest): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION vendor_billed_days(p_building_id bigint, p_from date, p_to date)
             RETURNS TABLE(starts_on date, ends_on date)
             LANGUAGE sql
             STABLE
            AS $$
              SELECT c.starts_on, c.ends_on FROM billing_cycles c
               WHERE c.building_id = p_building_id AND c.billing_mode = 'authorized_meter_billing'
                 AND c.status <> 'cancelled' AND NOT c.is_deleted
                 AND c.ends_on >= p_from AND c.starts_on <= COALESCE(p_to, 'infinity'){$missed}
               ORDER BY {$latest} LIMIT 1
            $$;
            SQL;
    }

    /**
     * issued_price_differences() of V7.67; $since: the day the use of a line began.
     *
     * @param  literal-string  $since
     * @return literal-string
     */
    private function priceDifferences(string $since): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION issued_price_differences(p_building_id bigint, p_line_id bigint DEFAULT NULL::bigint, p_except_id bigint DEFAULT NULL::bigint)
             RETURNS TABLE(invoice_line_id bigint, invoice_id bigint, tariff_version_id bigint, segment_from date, segment_to date, quantity numeric, billed_amount numeric, recalculated_amount numeric, difference numeric, charge_difference numeric)
             LANGUAGE plpgsql
             STABLE
            AS $$
            DECLARE line RECORD; rates RECORD; now_costs NUMERIC;
            BEGIN
              FOR line IN
                SELECT l.id, l.invoice_id AS bill_id, l.segment_from AS first_day, l.segment_to AS last_day, l.quantity AS used, l.unit AS counted_in,
                       l.tariff_version_id AS version_id, t.tariff_code, t.customer_category, a.meter_id,
                       {$since} AS used_since,
                       CASE s.split_method WHEN 'days' THEN 'days' ELSE 'auto' END AS split, l.line_total + done.amount AS so_far
                  FROM invoices i
                  JOIN invoice_lines l ON l.invoice_id = i.id AND l.line_type = 'gas_charge' AND NOT l.is_deleted
                  JOIN tariff_versions t ON t.id = l.tariff_version_id
                  JOIN billing_cycles c ON c.id = i.billing_cycle_id
                  JOIN building_billing_settings s ON s.id = c.billing_setting_id
                  LEFT JOIN meter_assignments a ON a.id = i.meter_assignment_id
                  LEFT JOIN meter_occupancy_assignments h ON h.id = i.meter_occupancy_assignment_id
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
                  FROM used_charge_segments(p_building_id, line.tariff_code, line.customer_category, line.first_day, line.last_day,
                                               line.used, line.counted_in, line.meter_id, line.used_since, line.split) m;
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
            SQL;
    }
};
