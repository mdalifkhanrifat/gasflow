<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gas or vendor changes within a month (Phase 8D-1, design V7.66; owner,
 * 2027-01-01). Measured before (doc/plan/probe-8d.php): a change verified
 * after the month's reading billed 480 m3 instead of 280, a meter nobody read
 * got a bill from its change reading, the second vendor of a month could not
 * bill at all, a vendor was replaced over issued bills, and any member
 * recorded and verified a change.
 *
 * - A reading taken at a supply change only splits the use between the rates
 *   (meter_reading_points()); how much was used comes from the other readings
 *   alone (meter_use_points()).
 * - Each vendor has billing cycles of its own (vendor_organization_id), and
 *   its invoices are in them. Together they never bill more than was used.
 * - Who supplies, and the gas itself, changes only on days no vendor has
 *   billed yet; the bills are cancelled first. A new rate of the same vendor
 *   may still be back-dated (V7.65).
 * - The building's organization records a change (gas_supply.record), not in
 *   the future; the rate may still be missing, as the new vendor sets it. It
 *   is verified with readings that fit the ones around them, and can be
 *   cancelled until the days are billed. Who verifies is left to the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'organization.admin' AND p.code = 'supply_change.verify';

            -- The days some vendor has billed, from one day to another (NULL: on).
            CREATE OR REPLACE FUNCTION vendor_billed_days(p_building_id BIGINT, p_from DATE, p_to DATE)
            RETURNS TABLE(starts_on DATE, ends_on DATE) LANGUAGE sql STABLE AS $$
              SELECT c.starts_on, c.ends_on FROM billing_cycles c
               WHERE c.building_id = p_building_id AND c.billing_mode = 'authorized_meter_billing'
                 AND c.status <> 'cancelled' AND NOT c.is_deleted
                 AND c.ends_on >= p_from AND c.starts_on <= COALESCE(p_to, 'infinity')
               ORDER BY c.ends_on DESC LIMIT 1
            $$;
            REVOKE EXECUTE ON FUNCTION vendor_billed_days(BIGINT, DATE, DATE) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION vendor_billed_days(BIGINT, DATE, DATE) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            -- The readings that say how much was used.
            CREATE OR REPLACE FUNCTION meter_use_points(p_meter_id BIGINT)
            RETURNS TABLE(point_on DATE, reading NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT ON (p.point_on) p.point_on, p.reading FROM (
                SELECT (mr.reading_taken_at AT TIME ZONE b.timezone)::date + 1 AS point_on, mr.current_reading AS reading, 2 AS priority
                  FROM meter_readings mr JOIN buildings b ON b.id = mr.building_id
                  WHERE mr.meter_id = p_meter_id AND mr.status IN ('submitted','approved')
                UNION ALL
                SELECT moa.valid_from, moa.opening_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled'
                UNION ALL
                SELECT moa.valid_to + 1, moa.closing_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled' AND moa.valid_to IS NOT NULL AND moa.closing_reading IS NOT NULL
                UNION ALL
                SELECT ma.valid_from, ma.opening_reading, 4
                  FROM meter_assignments ma WHERE ma.meter_id = p_meter_id AND ma.opening_reading IS NOT NULL
                UNION ALL
                SELECT m.installed_at, m.initial_reading, 5
                  FROM meters m WHERE m.id = p_meter_id AND m.installed_at IS NOT NULL
              ) p
              ORDER BY p.point_on, p.priority
            $$;
            GRANT EXECUTE ON FUNCTION meter_use_points(BIGINT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            -- Those, and the readings taken at verified supply changes, which come first on their day.
            CREATE OR REPLACE FUNCTION meter_reading_points(p_meter_id BIGINT)
            RETURNS TABLE(point_on DATE, reading NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT ON (p.point_on) p.point_on, p.reading FROM (
                SELECT sc.effective_on AS point_on, r.reading, 1 AS priority
                  FROM supply_change_readings r JOIN supply_changes sc ON sc.id = r.supply_change_id
                  WHERE r.meter_id = p_meter_id AND sc.status = 'verified'
                UNION ALL
                SELECT u.point_on, u.reading, 2 FROM meter_use_points(p_meter_id) u
              ) p
              ORDER BY p.point_on, p.priority
            $$;

            ALTER TABLE billing_cycles ADD COLUMN vendor_organization_id BIGINT REFERENCES organizations(id);
            -- The owner sees no row of these while row security is forced on it.
            ALTER TABLE billing_cycles NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE invoices NO FORCE ROW LEVEL SECURITY;
            ALTER TABLE building_vendor_assignments NO FORCE ROW LEVEL SECURITY;
            UPDATE billing_cycles c SET vendor_organization_id = COALESCE(
              (SELECT min(i.gas_vendor_organization_id) FROM invoices i WHERE i.billing_cycle_id = c.id),
              (SELECT a.vendor_organization_id FROM building_vendor_assignments a
                WHERE a.building_id = c.building_id AND a.assignment_type = 'gas_vendor' AND a.status IN ('active', 'ended')
                  AND a.valid_from <= c.ends_on ORDER BY a.valid_from DESC LIMIT 1))
             WHERE c.billing_mode = 'authorized_meter_billing';
            ALTER TABLE billing_cycles FORCE ROW LEVEL SECURITY;
            ALTER TABLE invoices FORCE ROW LEVEL SECURITY;
            ALTER TABLE building_vendor_assignments FORCE ROW LEVEL SECURITY;
            ALTER TABLE billing_cycles
              ADD CONSTRAINT ck_billing_cycles_vendor
                CHECK ((billing_mode = 'authorized_meter_billing') = (vendor_organization_id IS NOT NULL)),
              DROP CONSTRAINT ex_billing_cycles_no_overlap,
              ADD CONSTRAINT ex_billing_cycles_no_overlap EXCLUDE USING gist (
                building_id WITH =, billing_mode WITH =, (COALESCE(vendor_organization_id, 0)) WITH =, daterange(starts_on, ends_on, '[]') WITH &&
              ) WHERE (status <> 'cancelled' AND NOT is_deleted);

            DROP POLICY tenant_scope_billing_cycles ON billing_cycles;
            CREATE POLICY tenant_scope_billing_cycles ON billing_cycles
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                       AND (b.tenant_organization_id = app_current_organization_id()
                            OR billing_cycles.vendor_organization_id = app_current_organization_id())))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                       AND CASE billing_cycles.billing_mode
                             WHEN 'internal_cost_allocation' THEN b.tenant_organization_id = app_current_organization_id()
                             ELSE billing_cycles.vendor_organization_id = app_current_organization_id()
                                  AND organization_supplied_building(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on)
                           END));

            CREATE OR REPLACE FUNCTION validate_invoice_cycle_vendor() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE cycle_vendor BIGINT;
            BEGIN
              SELECT vendor_organization_id INTO cycle_vendor FROM billing_cycles WHERE id = NEW.billing_cycle_id;
              IF cycle_vendor <> NEW.gas_vendor_organization_id AND NOT lifecycle_override_active() THEN
                RAISE EXCEPTION 'Invoice % of vendor % is in a billing cycle of vendor %', NEW.invoice_no, NEW.gas_vendor_organization_id, cycle_vendor;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_invoice_cycle_vendor()');
            CREATE TRIGGER trg_validate_invoice_cycle_vendor
              BEFORE INSERT OR UPDATE OF billing_cycle_id, gas_vendor_organization_id ON invoices
              FOR EACH ROW EXECUTE FUNCTION validate_invoice_cycle_vendor();

            CREATE OR REPLACE FUNCTION validate_vendor_assignment_unbilled() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE served BOOLEAN; serves BOOLEAN; first_day DATE; last_day DATE; billed RECORD;
            BEGIN
              IF NEW.assignment_type <> 'gas_vendor' OR lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              served := TG_OP = 'UPDATE' AND OLD.status IN ('active', 'ended') AND NOT OLD.is_deleted;
              serves := NEW.status IN ('active', 'ended') AND NOT NEW.is_deleted;
              -- The days on which the vendor starts or stops to supply.
              IF served AND serves AND OLD.valid_from = NEW.valid_from THEN
                IF OLD.valid_to IS NOT DISTINCT FROM NEW.valid_to THEN
                  RETURN NEW;
                END IF;
                first_day := LEAST(OLD.valid_to, NEW.valid_to) + 1;
                last_day := GREATEST(COALESCE(OLD.valid_to, 'infinity'), COALESCE(NEW.valid_to, 'infinity'));
              ELSIF served OR serves THEN
                first_day := LEAST(CASE WHEN served THEN OLD.valid_from END, CASE WHEN serves THEN NEW.valid_from END);
                last_day := GREATEST(CASE WHEN served THEN COALESCE(OLD.valid_to, 'infinity') END,
                                     CASE WHEN serves THEN COALESCE(NEW.valid_to, 'infinity') END);
              ELSE
                RETURN NEW;
              END IF;
              PERFORM lock_billing_timeline(NEW.building_id);
              SELECT * INTO billed FROM vendor_billed_days(NEW.building_id, first_day, last_day);
              IF FOUND THEN
                RAISE EXCEPTION 'The gas of building % is billed from % to %: its vendor cannot change on those days',
                  NEW.building_id, billed.starts_on, billed.ends_on USING HINT = 'Cancel the bills first.';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_vendor_assignment_unbilled()');
            CREATE TRIGGER trg_validate_vendor_assignment_unbilled
              BEFORE INSERT OR UPDATE OF valid_from, valid_to, status, is_deleted ON building_vendor_assignments
              FOR EACH ROW EXECUTE FUNCTION validate_vendor_assignment_unbilled();

            ALTER TABLE supply_changes
              ALTER COLUMN tariff_version_id DROP NOT NULL,
              ADD CONSTRAINT fk_supply_change_vendor_assignment FOREIGN KEY (building_vendor_assignment_id, building_id, vendor_organization_id)
                REFERENCES building_vendor_assignments(id, building_id, vendor_organization_id);

            CREATE OR REPLACE FUNCTION validate_supply_change() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE local_day DATE; tariff tariff_versions%ROWTYPE; assignment building_vendor_assignments%ROWTYPE; billed RECORD; odd RECORD;
            BEGIN
              SELECT (NEW.changed_at AT TIME ZONE b.timezone)::date INTO local_day FROM buildings b WHERE b.id = NEW.building_id;
              IF NEW.effective_on NOT IN (local_day, local_day + 1) THEN
                RAISE EXCEPTION 'A supply change at % (building day %) takes effect that day or the next, not on %',
                  NEW.changed_at, local_day, NEW.effective_on;
              END IF;
              IF NEW.status <> 'cancelled' THEN
                SELECT * INTO tariff FROM tariff_versions WHERE id = NEW.tariff_version_id;
                IF FOUND AND (tariff.status NOT IN ('approved','active') OR tariff.effective_from > NEW.effective_on
                              OR (tariff.effective_to IS NOT NULL AND tariff.effective_to < NEW.effective_on)) THEN
                  RAISE EXCEPTION 'Tariff version % is not an approved rate on %', NEW.tariff_version_id, NEW.effective_on;
                END IF;
                SELECT * INTO assignment FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
                IF FOUND AND (assignment.status NOT IN ('active','ended') OR assignment.valid_from > NEW.effective_on
                              OR (assignment.valid_to IS NOT NULL AND assignment.valid_to < NEW.effective_on)) THEN
                  RAISE EXCEPTION 'Vendor assignment % does not supply the building on %', NEW.building_vendor_assignment_id, NEW.effective_on;
                END IF;
              END IF;
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              IF NEW.changed_at > now() THEN
                RAISE EXCEPTION 'A supply change at % is in the future', NEW.changed_at;
              END IF;

              -- A change counts while it is verified; a day that is billed keeps what it was billed by.
              IF NEW.status <> 'cancelled' OR OLD.status = 'verified' THEN
                PERFORM lock_billing_timeline(NEW.building_id);
                SELECT * INTO billed FROM vendor_billed_days(NEW.building_id, NEW.effective_on, NEW.effective_on);
                IF FOUND THEN
                  RAISE EXCEPTION 'The gas of building % is billed from % to %: its supply cannot change on %',
                    NEW.building_id, billed.starts_on, billed.ends_on, NEW.effective_on USING HINT = 'Cancel the bills first.';
                END IF;
              END IF;

              IF NEW.status = 'verified' AND OLD.status IS DISTINCT FROM 'verified' THEN
                IF NOT EXISTS (SELECT 1 FROM supply_change_readings r JOIN meters m ON m.id = r.meter_id
                                WHERE r.supply_change_id = NEW.id AND m.meter_type = 'main') THEN
                  RAISE EXCEPTION 'Supply change % needs a main meter reading before it is verified', NEW.id;
                END IF;
                SELECT m.meter_number, r.reading, before.reading AS known_before, after.reading AS known_after INTO odd
                  FROM supply_change_readings r JOIN meters m ON m.id = r.meter_id
                  LEFT JOIN LATERAL (SELECT p.reading FROM meter_reading_points(m.id) p
                                      WHERE p.point_on <= NEW.effective_on ORDER BY p.point_on DESC LIMIT 1) before ON true
                  LEFT JOIN LATERAL (SELECT p.reading FROM meter_reading_points(m.id) p
                                      WHERE p.point_on > NEW.effective_on ORDER BY p.point_on LIMIT 1) after ON true
                 WHERE r.supply_change_id = NEW.id
                   AND (meter_consumption(COALESCE(before.reading, m.initial_reading), r.reading, m.meter_factor, m.rollover_max) IS NULL
                        OR (after.reading IS NOT NULL AND meter_consumption(r.reading, after.reading, m.meter_factor, m.rollover_max) IS NULL))
                 LIMIT 1;
                IF FOUND THEN
                  RAISE EXCEPTION 'Supply change %: reading % of meter % does not lie between % and %', NEW.id, odd.reading, odd.meter_number,
                    COALESCE(odd.known_before::TEXT, 'its first reading'), COALESCE(odd.known_after::TEXT, 'later ones');
                END IF;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_supply_change()');

            UPDATE status_definitions SET is_terminal = false WHERE entity_name = 'supply_changes' AND code = 'verified';
            INSERT INTO status_transitions(entity_name, from_code, to_code, permission_code, requires_reason)
            VALUES ('supply_changes', 'verified', 'cancelled', 'supply_change.verify', true);

            -- Seen by everybody who sees the building; written by its own organization.
            DROP POLICY tenant_scope_supply_changes ON supply_changes;
            CREATE POLICY tenant_scope_supply_changes ON supply_changes
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_changes.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_changes.building_id
                                   AND b.tenant_organization_id = app_current_organization_id()));
            DROP POLICY tenant_scope_supply_change_readings ON supply_change_readings;
            CREATE POLICY tenant_scope_supply_change_readings ON supply_change_readings
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_change_readings.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_change_readings.building_id
                                   AND b.tenant_organization_id = app_current_organization_id()));
            SQL);

        DB::unprepared($this->unreadUse('meter_use_points'));
        DB::unprepared($this->invoiceUse(<<<'SQL'
            -- Every vendor of these days counts, each in a cycle of its own.
              SELECT COALESCE(sum(i.consumption), 0) INTO billed FROM invoices i JOIN billing_cycles c ON c.id = i.billing_cycle_id
               WHERE i.meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id AND i.billing_mode = NEW.billing_mode
                 AND i.id <> NEW.id AND i.status NOT IN ('draft', 'void')
                 AND c.starts_on <= cycle.ends_on AND c.ends_on >= cycle.starts_on;
            SQL));

        LifecycleSchema::freezeColumns('billing_cycles',
            ['building_id', 'reading_period_id', 'billing_mode', 'vendor_organization_id', 'billing_setting_id', 'period_year', 'period_month', 'starts_on', 'ends_on'],
            editableStatuses: ['draft'], name: 'schedule');
        foreach (['supply_changes', 'supply_change_readings'] as $table) {
            LifecycleSchema::requirePermission($table, 'gas_supply.record', ['INSERT', 'UPDATE'], 'building_id', first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE']);
        }
        LifecycleSchema::stampActorWhenStatus('supply_changes', 'recorded_by', ['recorded']);
        LifecycleSchema::stampActorWhenStatus('supply_changes', 'verified_by', ['verified']);
        LifecycleSchema::stampWhenStatus('supply_changes', 'verified_at', ['verified']);
        LifecycleSchema::requireChildrenStatus('building_vendor_assignments', child: 'supply_changes',
            foreignKey: 'building_vendor_assignment_id', whenStatuses: ['cancelled'], childStatuses: ['cancelled'], name: 'supply_changes');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_children_supply_changes ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_supply_changes_stamp_verified_at ON supply_changes;
            DROP TRIGGER IF EXISTS trg_supply_changes_stamp_verified_by ON supply_changes;
            DROP TRIGGER IF EXISTS trg_supply_changes_stamp_recorded_by ON supply_changes;
            DROP TRIGGER IF EXISTS trg_supply_changes_feature_module_billing ON supply_changes;
            DROP TRIGGER IF EXISTS trg_supply_change_readings_feature_module_billing ON supply_change_readings;
            DROP TRIGGER IF EXISTS trg_supply_changes_0_perm_gas_supply_record ON supply_changes;
            DROP TRIGGER IF EXISTS trg_supply_change_readings_0_perm_gas_supply_record ON supply_change_readings;
            DROP TRIGGER IF EXISTS trg_validate_vendor_assignment_unbilled ON building_vendor_assignments;
            DROP FUNCTION IF EXISTS validate_vendor_assignment_unbilled();
            DROP TRIGGER IF EXISTS trg_validate_invoice_cycle_vendor ON invoices;
            DROP FUNCTION IF EXISTS validate_invoice_cycle_vendor();

            DROP POLICY tenant_scope_supply_change_readings ON supply_change_readings;
            CREATE POLICY tenant_scope_supply_change_readings ON supply_change_readings
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_change_readings.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_change_readings.building_id));
            DROP POLICY tenant_scope_supply_changes ON supply_changes;
            CREATE POLICY tenant_scope_supply_changes ON supply_changes
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_changes.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = supply_changes.building_id));

            DELETE FROM status_transitions WHERE entity_name = 'supply_changes' AND from_code = 'verified';
            UPDATE status_definitions SET is_terminal = true WHERE entity_name = 'supply_changes' AND code = 'verified';

            CREATE OR REPLACE FUNCTION validate_supply_change() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE local_day DATE; tariff tariff_versions%ROWTYPE; assignment building_vendor_assignments%ROWTYPE;
            BEGIN
              SELECT (NEW.changed_at AT TIME ZONE b.timezone)::date INTO local_day FROM buildings b WHERE b.id = NEW.building_id;
              IF NEW.effective_on NOT IN (local_day, local_day + 1) THEN
                RAISE EXCEPTION 'A supply change at % (building day %) takes effect that day or the next, not on %',
                  NEW.changed_at, local_day, NEW.effective_on;
              END IF;
              SELECT * INTO tariff FROM tariff_versions WHERE id = NEW.tariff_version_id;
              IF FOUND AND (tariff.status NOT IN ('approved','active') OR tariff.effective_from > NEW.effective_on
                            OR (tariff.effective_to IS NOT NULL AND tariff.effective_to < NEW.effective_on)) THEN
                RAISE EXCEPTION 'Tariff version % is not an approved rate on %', NEW.tariff_version_id, NEW.effective_on;
              END IF;
              SELECT * INTO assignment FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
              IF FOUND AND (assignment.status NOT IN ('active','ended') OR assignment.valid_from > NEW.effective_on
                            OR (assignment.valid_to IS NOT NULL AND assignment.valid_to < NEW.effective_on)) THEN
                RAISE EXCEPTION 'Vendor assignment % does not supply the building on %', NEW.building_vendor_assignment_id, NEW.effective_on;
              END IF;
              IF NEW.status = 'verified' AND OLD.status IS DISTINCT FROM 'verified' AND NOT EXISTS (
                   SELECT 1 FROM supply_change_readings r JOIN meters m ON m.id = r.meter_id
                   WHERE r.supply_change_id = NEW.id AND m.meter_type = 'main') THEN
                RAISE EXCEPTION 'Supply change % needs a main meter reading before it is verified', NEW.id;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_supply_change()');
            ALTER TABLE supply_changes
              DROP CONSTRAINT fk_supply_change_vendor_assignment,
              ALTER COLUMN tariff_version_id SET NOT NULL;

            DROP POLICY tenant_scope_billing_cycles ON billing_cycles;
            CREATE POLICY tenant_scope_billing_cycles ON billing_cycles
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                       AND (b.tenant_organization_id = app_current_organization_id()
                            OR (billing_cycles.billing_mode = 'authorized_meter_billing'
                                AND organization_supplied_building(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on)))))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                       AND CASE billing_cycles.billing_mode
                             WHEN 'internal_cost_allocation' THEN b.tenant_organization_id = app_current_organization_id()
                             ELSE organization_supplied_building(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on)
                           END));
            SQL);

        LifecycleSchema::freezeColumns('billing_cycles',
            ['building_id', 'reading_period_id', 'billing_mode', 'billing_setting_id', 'period_year', 'period_month', 'starts_on', 'ends_on'],
            editableStatuses: ['draft'], name: 'schedule');
        DB::unprepared($this->unreadUse('meter_reading_points'));
        DB::unprepared($this->invoiceUse(<<<'SQL'
              SELECT COALESCE(sum(consumption), 0) INTO billed FROM invoices
               WHERE billing_cycle_id = NEW.billing_cycle_id AND meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id
                 AND id <> NEW.id AND status NOT IN ('draft', 'void');
            SQL));

        DB::unprepared(<<<'SQL'
            ALTER TABLE billing_cycles
              DROP CONSTRAINT ex_billing_cycles_no_overlap,
              DROP CONSTRAINT ck_billing_cycles_vendor,
              DROP COLUMN vendor_organization_id,
              ADD CONSTRAINT ex_billing_cycles_no_overlap EXCLUDE USING gist (
                building_id WITH =, billing_mode WITH =, daterange(starts_on, ends_on, '[]') WITH &&
              ) WHERE (status <> 'cancelled' AND NOT is_deleted);

            CREATE OR REPLACE FUNCTION meter_reading_points(p_meter_id BIGINT)
            RETURNS TABLE(point_on DATE, reading NUMERIC) LANGUAGE sql STABLE AS $$
              SELECT DISTINCT ON (p.point_on) p.point_on, p.reading FROM (
                SELECT sc.effective_on AS point_on, r.reading, 1 AS priority
                  FROM supply_change_readings r JOIN supply_changes sc ON sc.id = r.supply_change_id
                  WHERE r.meter_id = p_meter_id AND sc.status = 'verified'
                UNION ALL
                SELECT (mr.reading_taken_at AT TIME ZONE b.timezone)::date + 1, mr.current_reading, 2
                  FROM meter_readings mr JOIN buildings b ON b.id = mr.building_id
                  WHERE mr.meter_id = p_meter_id AND mr.status IN ('submitted','approved')
                UNION ALL
                SELECT moa.valid_from, moa.opening_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled'
                UNION ALL
                SELECT moa.valid_to + 1, moa.closing_reading, 3
                  FROM meter_occupancy_assignments moa JOIN meter_assignments ma ON ma.id = moa.meter_assignment_id
                  WHERE ma.meter_id = p_meter_id AND moa.status <> 'cancelled' AND moa.valid_to IS NOT NULL AND moa.closing_reading IS NOT NULL
                UNION ALL
                SELECT ma.valid_from, ma.opening_reading, 4
                  FROM meter_assignments ma WHERE ma.meter_id = p_meter_id AND ma.opening_reading IS NOT NULL
                UNION ALL
                SELECT m.installed_at, m.initial_reading, 5
                  FROM meters m WHERE m.id = p_meter_id AND m.installed_at IS NOT NULL
              ) p
              ORDER BY p.point_on, p.priority
            $$;
            DROP FUNCTION meter_use_points(BIGINT);
            DROP FUNCTION vendor_billed_days(BIGINT, DATE, DATE);
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code = 'supply_change.verify');
            SQL);
    }

    /**
     * reading_period_unread_use() of V7.60, by the readings of the given function.
     *
     * @param  literal-string  $points
     * @return literal-string
     */
    private function unreadUse(string $points): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION reading_period_unread_use(p_period_id bigint)
             RETURNS TABLE(meter_id bigint, meter_assignment_id bigint, last_day date, from_reading numeric, to_reading numeric, consumption numeric)
             LANGUAGE sql
             STABLE
            AS $$
              WITH placed AS (
                SELECT ma.id, ma.meter_id, ma.valid_from, ma.valid_to, ma.closing_reading, rp.starts_on, rp.ends_on
                  FROM reading_periods rp JOIN meter_assignments ma ON ma.building_id = rp.building_id
                  WHERE rp.id = p_period_id AND NOT ma.is_deleted
                    AND ma.valid_from <= rp.ends_on AND (ma.valid_to IS NULL OR ma.valid_to >= rp.starts_on)
              ), known AS (
                -- A reading counts from the day after it was taken, as in {$points}().
                SELECT DISTINCT ON (found.id, found.point_on) found.* FROM (
                  SELECT p.id, p.meter_id, p.valid_to + 1 AS point_on, p.closing_reading AS reading, 1 AS priority
                    FROM placed p WHERE p.closing_reading IS NOT NULL AND p.valid_to <= p.ends_on
                  UNION ALL
                  SELECT p.id, p.meter_id, point.point_on, point.reading, 2
                    FROM placed p CROSS JOIN LATERAL {$points}(p.meter_id) point
                    WHERE point.point_on > greatest(p.valid_from, p.starts_on)
                      AND point.point_on <= least(p.valid_to, p.ends_on) + 1
                ) found ORDER BY found.id, found.point_on, found.priority
              )
              SELECT k.meter_id, k.id, k.point_on - 1, before.reading, k.reading,
                     COALESCE(meter_consumption(before.reading, k.reading, m.meter_factor, m.rollover_max), 0)
                FROM known k
                JOIN meters m ON m.id = k.meter_id
                CROSS JOIN LATERAL (SELECT COALESCE(
                  (SELECT point.reading FROM {$points}(k.meter_id) point
                    WHERE point.point_on < k.point_on ORDER BY point.point_on DESC LIMIT 1), m.initial_reading) AS reading) before
                -- Up to a reading of a period the use is in that reading.
                WHERE NOT EXISTS (SELECT 1 FROM meter_readings r JOIN buildings b ON b.id = r.building_id
                                   WHERE r.meter_id = k.meter_id AND NOT r.is_deleted AND r.status IN ('submitted', 'approved')
                                     AND (r.reading_taken_at AT TIME ZONE b.timezone)::date + 1 = k.point_on)
                  AND before.reading <> k.reading
                ORDER BY k.point_on, k.meter_id
            $$;
            SQL;
    }

    /**
     * validate_invoice_use() of V7.62, with the given count of what is billed already.
     *
     * @param  literal-string  $billed
     * @return literal-string
     */
    private function invoiceUse(string $billed): string
    {
        return <<<SQL
            CREATE OR REPLACE FUNCTION validate_invoice_use()
             RETURNS trigger
             LANGUAGE plpgsql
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
            {$billed}

              -- A vendor that supplied only some of the days bills a share, never more than what is left.
              SELECT valid_from, valid_to INTO handover FROM meter_occupancy_assignments WHERE id = NEW.meter_occupancy_assignment_id;
              SELECT valid_from, valid_to INTO vendor FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
              whole := vendor.valid_from <= greatest(handover.valid_from, cycle.starts_on)
                AND COALESCE(vendor.valid_to, 'infinity') >= least(COALESCE(handover.valid_to, 'infinity'), cycle.ends_on);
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
            SELECT adopt_integrity_check('validate_invoice_use()');
            SQL;
    }
};
