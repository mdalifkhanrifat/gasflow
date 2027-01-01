<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Use since the last reading, shared over all of its days (Phase 8D-4, design
 * V7.67; owner, 2027-01-01). A meter not read in a month is billed for both
 * months with the next one. Its use was shared between the vendors and rates
 * of the billed month by the days of that month alone: of 370 m3, 90 before a
 * change and 280 since, 33.64 and 336.36 were billed.
 *
 * - The first rate of a bill now also weighs the days between the reading
 *   before (meter_used_since()) and the first day of the bill, by the
 *   meter's own readings, the main meters' or the days
 *   (used_charge_segments()).
 * - metered_charge_segments() is the same for a use that began on p_from.
 * - Pricing an issued bill again shares its first line the same way, and no
 *   other line, as those begin at a change.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- The day a bill's use began: of the last reading that says what the meter showed before it, at most the bill's first day.
            CREATE OR REPLACE FUNCTION meter_used_since(p_meter_id BIGINT, p_previous_reading NUMERIC, p_first_day DATE, p_last_day DATE)
            RETURNS DATE LANGUAGE sql STABLE AS $$
              SELECT least(p_first_day, (
                SELECT max(u.point_on) FROM meter_use_points(p_meter_id) u
                 WHERE u.point_on <= p_last_day AND round(u.reading, 6) = round(p_previous_reading, 6)))
            $$;
            SQL);
        DB::unprepared($this->chargeSegments('used_charge_segments', ', p_since date', 'COALESCE(least(p_since, p_from), p_from)'));
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION metered_charge_segments(p_building_id bigint, p_tariff_code text, p_customer_category text, p_from date, p_to date, p_consumption numeric, p_unit text, p_meter_id bigint, p_split text DEFAULT 'auto')
             RETURNS TABLE(segment_from date, segment_to date, days integer, building_vendor_assignment_id bigint, vendor_organization_id bigint, tariff_version_id bigint, version_no integer, rate numeric, unit character varying, currency character, quantity numeric, amount numeric, split_method text)
             LANGUAGE sql STABLE AS $$
              SELECT * FROM used_charge_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to, p_consumption, p_unit, p_meter_id, p_from, p_split)
            $$;
            REVOKE EXECUTE ON FUNCTION meter_used_since(BIGINT, NUMERIC, DATE, DATE),
              used_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION meter_used_since(BIGINT, NUMERIC, DATE, DATE),
              used_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, TEXT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;
            SQL);
        DB::unprepared($this->priceDifferences('used_charge_segments', ', line.used_since', <<<'SQL'
            CASE WHEN l.segment_from = greatest(h.valid_from, c.starts_on)
                       THEN meter_used_since(a.meter_id, i.previous_reading, l.segment_from, c.ends_on) ELSE l.segment_from END
            SQL));
    }

    public function down(): void
    {
        DB::unprepared($this->priceDifferences('metered_charge_segments', '', 'l.segment_from'));
        DB::unprepared($this->chargeSegments('metered_charge_segments', '', 'p_from'));
        DB::unprepared(<<<'SQL'
            DROP FUNCTION used_charge_segments(BIGINT, TEXT, TEXT, DATE, DATE, NUMERIC, TEXT, BIGINT, DATE, TEXT);
            DROP FUNCTION meter_used_since(BIGINT, NUMERIC, DATE, DATE);
            SQL);
    }

    /**
     * The use of a meter shared between the rates and vendors of its days;
     * the first takes its share from the day given by $since.
     *
     * @param  literal-string  $name
     * @param  literal-string  $extra
     * @param  literal-string  $since
     * @return literal-string
     */
    private function chargeSegments(string $name, string $extra, string $since): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION {$name}(p_building_id bigint, p_tariff_code text, p_customer_category text, p_from date, p_to date, p_consumption numeric, p_unit text, p_meter_id bigint{$extra}, p_split text DEFAULT 'auto')
             RETURNS TABLE(segment_from date, segment_to date, days integer, building_vendor_assignment_id bigint, vendor_organization_id bigint, tariff_version_id bigint, version_no integer, rate numeric, unit character varying, currency character, quantity numeric, amount numeric, split_method text)
             LANGUAGE plpgsql
             STABLE
            AS $$
            DECLARE
              boundaries DATE[];
              candidate TEXT;
              method TEXT;
              meter_ids BIGINT[];
              weights NUMERIC[];
              weight_total NUMERIC;
              remaining NUMERIC := p_consumption;
              seg RECORD;
              i INTEGER := 0;
              n INTEGER;
            BEGIN
              IF p_split IS NULL OR p_split NOT IN ('auto','own_meter','main_meter','days') THEN
                RAISE EXCEPTION 'Unknown split method %: use auto, own_meter, main_meter or days', p_split;
              END IF;

              -- The daily-average rows also validate the period, consumption, gaps and unit.
              SELECT count(*) INTO n FROM tariff_charge_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to, p_consumption, p_unit);
              SELECT COALESCE(array_agg(s.segment_from ORDER BY s.segment_from), '{}') INTO boundaries
                FROM tariff_rate_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to) s
                WHERE s.segment_from > p_from;

              IF n = 1 THEN
                method := 'single_rate';
              END IF;

              -- Try the requested method, or for auto the most precise one first.
              FOREACH candidate IN ARRAY CASE WHEN p_split = 'auto' THEN ARRAY['own_meter','main_meter','days'] ELSE ARRAY[p_split] END LOOP
                EXIT WHEN method IS NOT NULL;
                IF candidate = 'days' THEN
                  SELECT array_agg(s.segment_to - CASE WHEN s.segment_from = p_from THEN {$since} ELSE s.segment_from END + 1 ORDER BY s.segment_from),
                         p_to - {$since} + 1 INTO weights, weight_total
                    FROM tariff_rate_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to) s;
                  method := 'days';
                  EXIT;
                END IF;

                -- The meters read (verified) at every supply change inside the period.
                SELECT COALESCE(array_agg(m.id), '{}') INTO meter_ids FROM meters m
                  WHERE m.building_id = p_building_id
                    AND CASE WHEN candidate = 'own_meter' THEN m.id = p_meter_id ELSE m.meter_type = 'main' END
                    AND NOT EXISTS (
                      SELECT 1 FROM unnest(boundaries) b WHERE NOT EXISTS (
                        SELECT 1 FROM supply_changes sc JOIN supply_change_readings r ON r.supply_change_id = sc.id
                        WHERE sc.building_id = p_building_id AND sc.status = 'verified' AND sc.effective_on = b AND r.meter_id = m.id));
                IF cardinality(meter_ids) = 0 THEN
                  CONTINUE WHEN p_split = 'auto';
                  IF candidate = 'own_meter' THEN
                    RAISE EXCEPTION 'Meter % was not read at every supply change from % to %', p_meter_id, p_from, p_to;
                  END IF;
                  RAISE EXCEPTION 'No main meter of building % was read at every supply change from % to %', p_building_id, p_from, p_to;
                END IF;

                SELECT array_agg(w ORDER BY s.segment_from) INTO weights
                  FROM tariff_rate_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to) s,
                  LATERAL (SELECT CASE WHEN bool_or(u IS NULL) THEN NULL ELSE sum(u) END AS w
                           FROM (SELECT meter_usage_between(mid, CASE WHEN s.segment_from = p_from THEN {$since} ELSE s.segment_from END, s.segment_to) AS u FROM unnest(meter_ids) mid) x) wt;
                SELECT sum(w) INTO weight_total FROM unnest(weights) w;
                IF weight_total IS NULL OR weight_total <= 0 OR EXISTS (SELECT 1 FROM unnest(weights) w WHERE w IS NULL) THEN
                  CONTINUE WHEN p_split = 'auto';
                  RAISE EXCEPTION 'The % readings from % to % are incomplete or go down; they cannot split the consumption', candidate, p_from, p_to;
                END IF;
                method := candidate;
              END LOOP;

              FOR seg IN SELECT * FROM tariff_charge_segments(p_building_id, p_tariff_code, p_customer_category, p_from, p_to, p_consumption, p_unit) LOOP
                i := i + 1;
                segment_from := seg.segment_from; segment_to := seg.segment_to; days := seg.days;
                building_vendor_assignment_id := seg.building_vendor_assignment_id;
                vendor_organization_id := seg.vendor_organization_id;
                tariff_version_id := seg.tariff_version_id; version_no := seg.version_no;
                rate := seg.rate; unit := seg.unit; currency := seg.currency;
                split_method := method;
                -- The last one takes the remainder.
                IF i = n THEN
                  quantity := round(remaining, 6);
                ELSE
                  quantity := round(p_consumption * weights[i] / weight_total, 6);
                  remaining := remaining - quantity;
                END IF;
                amount := round(quantity * seg.rate, 2);
                RETURN NEXT;
              END LOOP;
            END; $$
            SQL;
    }

    /**
     * issued_price_differences() of V7.65, shared by the given function.
     *
     * @param  literal-string  $split
     * @param  literal-string  $extra
     * @param  literal-string  $since
     * @return literal-string
     */
    private function priceDifferences(string $split, string $extra, string $since): string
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
                  FROM {$split}(p_building_id, line.tariff_code, line.customer_category, line.first_day, line.last_day,
                                               line.used, line.counted_in, line.meter_id{$extra}, line.split) m;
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
            END; $$
            SQL;
    }
};
