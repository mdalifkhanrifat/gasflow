<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliations count what was used before a change (Phase 7J-1, design
 * V7.60; owner, 2026-12-31). Measured before (doc/plan/probe-7j.mjs): what
 * a tenant used before moving out within the period, and what a meter
 * measured before it was replaced or taken out, is in no reading of it, so
 * the other meters added up to 134 instead of 154.
 *
 * - reading_period_unread_use() lists those parts: up to each known reading
 *   of the period that is no reading of a period (a handover, the end of a
 *   placement, a supply change), from the known reading before it.
 * - reading_period_totals() adds them to the approved consumption, for the
 *   main meter too. The API and the check both use it.
 *
 * Reconciliations made before keep their numbers.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION reading_period_unread_use(p_period_id BIGINT)
            RETURNS TABLE(meter_id BIGINT, meter_assignment_id BIGINT, last_day DATE, from_reading NUMERIC, to_reading NUMERIC, consumption NUMERIC)
            LANGUAGE sql STABLE AS $$
              WITH placed AS (
                SELECT ma.id, ma.meter_id, ma.valid_from, ma.valid_to, ma.closing_reading, rp.starts_on, rp.ends_on
                  FROM reading_periods rp JOIN meter_assignments ma ON ma.building_id = rp.building_id
                  WHERE rp.id = p_period_id AND NOT ma.is_deleted
                    AND ma.valid_from <= rp.ends_on AND (ma.valid_to IS NULL OR ma.valid_to >= rp.starts_on)
              ), known AS (
                -- A reading counts from the day after it was taken, as in meter_reading_points().
                SELECT DISTINCT ON (found.id, found.point_on) found.* FROM (
                  SELECT p.id, p.meter_id, p.valid_to + 1 AS point_on, p.closing_reading AS reading, 1 AS priority
                    FROM placed p WHERE p.closing_reading IS NOT NULL AND p.valid_to <= p.ends_on
                  UNION ALL
                  SELECT p.id, p.meter_id, point.point_on, point.reading, 2
                    FROM placed p CROSS JOIN LATERAL meter_reading_points(p.meter_id) point
                    WHERE point.point_on > greatest(p.valid_from, p.starts_on)
                      AND point.point_on <= least(p.valid_to, p.ends_on) + 1
                ) found ORDER BY found.id, found.point_on, found.priority
              )
              SELECT k.meter_id, k.id, k.point_on - 1, before.reading, k.reading,
                     COALESCE(meter_consumption(before.reading, k.reading, m.meter_factor, m.rollover_max), 0)
                FROM known k
                JOIN meters m ON m.id = k.meter_id
                CROSS JOIN LATERAL (SELECT COALESCE(
                  (SELECT point.reading FROM meter_reading_points(k.meter_id) point
                    WHERE point.point_on < k.point_on ORDER BY point.point_on DESC LIMIT 1), m.initial_reading) AS reading) before
                -- Up to a reading of a period the use is in that reading.
                WHERE NOT EXISTS (SELECT 1 FROM meter_readings r JOIN buildings b ON b.id = r.building_id
                                   WHERE r.meter_id = k.meter_id AND NOT r.is_deleted AND r.status IN ('submitted', 'approved')
                                     AND (r.reading_taken_at AT TIME ZONE b.timezone)::date + 1 = k.point_on)
                  AND before.reading <> k.reading
                ORDER BY k.point_on, k.meter_id
            $$;

            -- main is null when the main meter was not read.
            CREATE OR REPLACE FUNCTION reading_period_totals(p_period_id BIGINT, p_main_meter_id BIGINT)
            RETURNS TABLE(main NUMERIC, others NUMERIC) LANGUAGE sql STABLE AS $$
              WITH read AS (
                SELECT sum(r.consumption) FILTER (WHERE r.meter_id = p_main_meter_id) AS main,
                       COALESCE(sum(r.consumption) FILTER (WHERE m.meter_type <> 'main'), 0) AS others
                  FROM meter_readings r JOIN meters m ON m.id = r.meter_id
                  WHERE r.reading_period_id = p_period_id AND r.status = 'approved' AND NOT r.is_deleted
              ), unread AS (
                SELECT COALESCE(sum(u.consumption) FILTER (WHERE m.meter_type = 'main'), 0) AS main,
                       COALESCE(sum(u.consumption) FILTER (WHERE m.meter_type <> 'main'), 0) AS others
                  FROM reading_period_unread_use(p_period_id) u JOIN meters m ON m.id = u.meter_id
              )
              SELECT read.main + unread.main, read.others + unread.others FROM read, unread
            $$;

            CREATE OR REPLACE FUNCTION meter_reconciliation_guard_values() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              main_total NUMERIC;
              other_total NUMERIC;
            BEGIN
              -- A main meter of another building or type, or a period of another building, is reported by its constraints.
              IF lifecycle_override_active()
                 OR NOT EXISTS (SELECT 1 FROM meters WHERE id = NEW.main_meter_id AND building_id = NEW.building_id AND meter_type = 'main')
                 OR NOT EXISTS (SELECT 1 FROM reading_periods WHERE id = NEW.reading_period_id AND building_id = NEW.building_id) THEN
                RETURN NEW;
              END IF;
              SELECT totals.main, totals.others INTO main_total, other_total
                FROM reading_period_totals(NEW.reading_period_id, NEW.main_meter_id) totals;

              IF main_total IS NULL THEN
                RAISE EXCEPTION 'meter_reconciliations: main meter % has no approved reading in period %', NEW.main_meter_id, NEW.reading_period_id
                  USING HINT = 'A period without a reading of its main meter cannot be reconciled.';
              END IF;
              IF NEW.main_consumption <> main_total OR NEW.submeter_total <> other_total THEN
                RAISE EXCEPTION 'meter_reconciliations: totals % and % are not those of the approved readings (% and %)',
                  NEW.main_consumption, NEW.submeter_total, main_total, other_total;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('meter_reconciliation_guard_values()');
            SQL);
    }

    /** The check as V7.58 left it. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION meter_reconciliation_guard_values() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              main_total NUMERIC;
              other_total NUMERIC;
            BEGIN
              -- A main meter of another building or type, or a period of another building, is reported by its constraints.
              IF lifecycle_override_active()
                 OR NOT EXISTS (SELECT 1 FROM meters WHERE id = NEW.main_meter_id AND building_id = NEW.building_id AND meter_type = 'main')
                 OR NOT EXISTS (SELECT 1 FROM reading_periods WHERE id = NEW.reading_period_id AND building_id = NEW.building_id) THEN
                RETURN NEW;
              END IF;
              SELECT sum(r.consumption) FILTER (WHERE r.meter_id = NEW.main_meter_id),
                     COALESCE(sum(r.consumption) FILTER (WHERE m.meter_type <> 'main'), 0)
                INTO main_total, other_total
                FROM meter_readings r JOIN meters m ON m.id = r.meter_id
                WHERE r.reading_period_id = NEW.reading_period_id AND r.building_id = NEW.building_id
                  AND r.status = 'approved' AND NOT r.is_deleted;

              IF main_total IS NULL THEN
                RAISE EXCEPTION 'meter_reconciliations: main meter % has no approved reading in period %', NEW.main_meter_id, NEW.reading_period_id
                  USING HINT = 'A period without a reading of its main meter cannot be reconciled.';
              END IF;
              IF NEW.main_consumption <> main_total OR NEW.submeter_total <> other_total THEN
                RAISE EXCEPTION 'meter_reconciliations: totals % and % are not those of the approved readings (% and %)',
                  NEW.main_consumption, NEW.submeter_total, main_total, other_total;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('meter_reconciliation_guard_values()');
            DROP FUNCTION IF EXISTS reading_period_totals(BIGINT, BIGINT);
            DROP FUNCTION IF EXISTS reading_period_unread_use(BIGINT);
            SQL);
    }
};
