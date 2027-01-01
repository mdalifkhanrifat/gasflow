<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Monthly bills that agree with the meters (Phase 8B-1, design V7.62).
 * Measured before (doc/plan/probe-8.sql, cases 12–16, 21–27, 51, 52, 54): an
 * invoice was issued in a cycle that never calculated, without a day to pay
 * by; its use, rate and totals could be any numbers; the same use was billed
 * twice; a void invoice blocked its correction; and a gas vendor read and
 * changed the invoices of the building owner's own stream.
 *
 * - billable_meter_use() says what each handover used in a cycle, with the
 *   reading that says so. Approving an invoice compares it: the gas lines add
 *   up to its use, and its use is that of the meter, once, in one stream.
 * - A gas line costs quantity × the rate of its tariff version, and no day is
 *   on an invoice twice.
 * - Steps: drafts while the cycle calculates or is in review, approval in
 *   review, issue once the cycle is approved. An approved cycle goes back to
 *   review (with a reason) until its first invoice is issued.
 * - The collector of a stream writes its cycles and invoices; the building's
 *   owner reads the vendor's, a vendor only its own.
 */
return new class extends Migration
{
    private const array BILLED_COLUMNS = [
        'public_id', 'building_id', 'billing_cycle_id', 'flat_id', 'customer_id', 'meter_assignment_id',
        'meter_occupancy_assignment_id', 'gas_vendor_organization_id', 'gas_vendor_name_snapshot',
        'building_vendor_assignment_id', 'tariff_version_id', 'invoice_no', 'billing_mode', 'segment_no',
        'customer_name_snapshot', 'customer_address_snapshot', 'flat_code_snapshot', 'meter_number_snapshot',
        'unit_snapshot', 'previous_reading', 'current_reading', 'consumption', 'meter_factor_snapshot',
        'tariff_code_snapshot', 'tariff_version_snapshot', 'tariff_rate_snapshot', 'currency',
        'subtotal', 'tax_total', 'discount_total', 'credit_total', 'total',
    ];

    private const array ISSUED = ['issued', 'partially_paid', 'paid', 'overdue', 'written_off'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('billing.view',   'See the billing cycles and invoices of a building'),
              ('billing.manage', 'Draft the billing cycles and invoices of a building');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      ARRAY['billing.view']),
                ('organization.admin',        ARRAY['billing.view', 'billing.manage', 'billing_cycle.approve', 'billing_cycle.cancel',
                                                    'billing_cycle.lock', 'invoice.approve', 'invoice.issue', 'invoice.void']),
                ('organization.vendor_staff', ARRAY['billing.view']),
                ('building.manager',          ARRAY['billing.view', 'billing.manage'])
              ) AS v(role_code, permission_codes)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = ANY (v.permission_codes);

            INSERT INTO status_transitions(entity_name, from_code, to_code, permission_code, requires_reason) VALUES
              ('billing_cycles', 'approved', 'review', 'billing_cycle.approve', TRUE);

            ALTER TABLE invoices
              ADD COLUMN meter_reading_id BIGINT REFERENCES meter_readings(id),
              ADD CONSTRAINT ck_invoices_issue_days
                CHECK (status IN ('draft', 'approved', 'void') OR (issued_at IS NOT NULL AND due_at IS NOT NULL));
            CREATE INDEX idx_invoices_meter_reading ON invoices(meter_reading_id);
            CREATE INDEX idx_invoices_handover ON invoices(meter_occupancy_assignment_id);

            -- A void invoice leaves its place to the one that corrects it.
            DROP INDEX uq_invoice_cycle_occupancy_segment;
            DROP INDEX uq_invoice_cycle_flat_segment_without_occupancy;
            CREATE UNIQUE INDEX uq_invoice_cycle_occupancy_segment
              ON invoices(billing_cycle_id, meter_occupancy_assignment_id, segment_no)
              WHERE meter_occupancy_assignment_id IS NOT NULL AND status <> 'void';
            CREATE UNIQUE INDEX uq_invoice_cycle_flat_segment_without_occupancy
              ON invoices(billing_cycle_id, flat_id, segment_no)
              WHERE meter_occupancy_assignment_id IS NULL AND status <> 'void';

            ALTER TABLE invoice_lines
              ADD CONSTRAINT ck_invoice_lines_gas_charge_total
                CHECK (line_type <> 'gas_charge' OR (quantity >= 0 AND line_total = round(quantity * unit_rate, 2))),
              ADD CONSTRAINT ex_invoice_lines_gas_days_once
                EXCLUDE USING gist (invoice_id WITH =, daterange(segment_from, segment_to, '[]') WITH &&)
                WHERE (line_type = 'gas_charge' AND NOT is_deleted);

            -- What each placement and handover used in the approved reading periods inside the days (no handover: an empty flat, a main or common meter).
            CREATE OR REPLACE FUNCTION billable_meter_use(p_building_id BIGINT, p_from DATE, p_to DATE)
            RETURNS TABLE(meter_id BIGINT, meter_assignment_id BIGINT, meter_occupancy_assignment_id BIGINT, meter_reading_id BIGINT,
                          last_day DATE, previous_reading NUMERIC, current_reading NUMERIC, consumption NUMERIC)
            LANGUAGE sql STABLE AS $$
              WITH periods AS (
                SELECT p.id, b.timezone FROM reading_periods p JOIN buildings b ON b.id = p.building_id
                 WHERE p.building_id = p_building_id AND p.status IN ('approved', 'locked') AND NOT p.is_deleted
                   AND p.starts_on >= p_from AND p.ends_on <= p_to
              ), parts AS (
                SELECT r.meter_id, r.meter_assignment_id, r.meter_occupancy_assignment_id AS handover_id, r.id AS reading_id,
                       (r.reading_taken_at AT TIME ZONE p.timezone)::date AS day, r.previous_reading, r.current_reading, r.consumption
                  FROM periods p JOIN meter_readings r ON r.reading_period_id = p.id
                 WHERE r.status = 'approved' AND NOT r.is_deleted
                UNION ALL
                -- Used up to a handover, a change of meter or a change of supply.
                SELECT u.meter_id, u.meter_assignment_id, NULL, NULL, u.last_day, u.from_reading, u.to_reading, u.consumption
                  FROM periods p CROSS JOIN LATERAL reading_period_unread_use(p.id) u
              ), used AS (
                SELECT x.*, COALESCE(x.handover_id, (
                         SELECT h.id FROM meter_occupancy_assignments h
                          WHERE h.meter_assignment_id = x.meter_assignment_id AND h.is_billing_responsible
                            AND h.status <> 'cancelled' AND NOT h.is_deleted
                            AND x.day BETWEEN h.valid_from AND COALESCE(h.valid_to, 'infinity'))) AS responsible_id
                  FROM parts x
              )
              SELECT u.meter_id, u.meter_assignment_id, u.responsible_id,
                     (array_agg(u.reading_id ORDER BY u.day DESC) FILTER (WHERE u.reading_id IS NOT NULL))[1],
                     max(u.day),
                     (array_agg(u.previous_reading ORDER BY u.day))[1],
                     (array_agg(u.current_reading ORDER BY u.day DESC))[1],
                     sum(u.consumption)
                FROM used u
               GROUP BY u.meter_id, u.meter_assignment_id, u.responsible_id
            $$;
            REVOKE EXECUTE ON FUNCTION billable_meter_use(BIGINT, DATE, DATE) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION billable_meter_use(BIGINT, DATE, DATE) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION validate_invoice_use() RETURNS TRIGGER LANGUAGE plpgsql AS $$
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
              SELECT COALESCE(sum(consumption), 0) INTO billed FROM invoices
               WHERE billing_cycle_id = NEW.billing_cycle_id AND meter_occupancy_assignment_id = NEW.meter_occupancy_assignment_id
                 AND id <> NEW.id AND status NOT IN ('draft', 'void');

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
            CREATE TRIGGER trg_validate_invoice_use BEFORE UPDATE OF status ON invoices
              FOR EACH ROW EXECUTE FUNCTION validate_invoice_use();

            CREATE OR REPLACE FUNCTION validate_gas_line_price() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE tariff RECORD; counted_in TEXT;
            BEGIN
              IF NEW.line_type <> 'gas_charge' OR lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              SELECT rate, unit INTO tariff FROM tariff_versions WHERE id = NEW.tariff_version_id;
              -- A missing invoice or tariff version is reported by its foreign key.
              IF FOUND AND (NEW.unit_rate, NEW.unit) IS DISTINCT FROM (tariff.rate, tariff.unit) THEN
                RAISE EXCEPTION 'Gas line at % per %: tariff version % is % per %',
                  NEW.unit_rate, NEW.unit, NEW.tariff_version_id, tariff.rate, tariff.unit;
              END IF;
              SELECT unit_snapshot INTO counted_in FROM invoices WHERE id = NEW.invoice_id;
              IF FOUND AND counted_in IS DISTINCT FROM NEW.unit THEN
                RAISE EXCEPTION 'Gas line in %: invoice % counts in %', NEW.unit, NEW.invoice_id, counted_in;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_gas_line_price()');
            CREATE TRIGGER trg_validate_invoice_line_zz_price
              BEFORE INSERT OR UPDATE OF invoice_id, line_type, tariff_version_id, unit, unit_rate ON invoice_lines
              FOR EACH ROW EXECUTE FUNCTION validate_gas_line_price();

            -- Whether the organization was the building's gas vendor on one of the days.
            CREATE OR REPLACE FUNCTION organization_supplied_building(p_organization_id BIGINT, p_building_id BIGINT, p_from DATE, p_to DATE)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT EXISTS (
                SELECT 1 FROM building_vendor_assignments a
                 WHERE a.building_id = p_building_id AND a.vendor_organization_id = p_organization_id
                   AND a.assignment_type = 'gas_vendor' AND a.status IN ('active', 'ended') AND NOT a.is_deleted
                   AND a.valid_from <= p_to AND (a.valid_to IS NULL OR a.valid_to >= p_from))
            $$;
            REVOKE EXECUTE ON FUNCTION organization_supplied_building(BIGINT, BIGINT, DATE, DATE) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION organization_supplied_building(BIGINT, BIGINT, DATE, DATE) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            -- Who collects a stream writes it; the building's owner reads the vendor's too.
            DROP POLICY tenant_scope_billing_cycles ON billing_cycles;
            CREATE POLICY tenant_scope_billing_cycles ON billing_cycles
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                              AND (b.tenant_organization_id = app_current_organization_id()
                                   OR (billing_cycles.billing_mode = 'authorized_meter_billing'
                                       AND organization_supplied_building(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on)))))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id
                              AND CASE billing_cycles.billing_mode
                                    WHEN 'internal_cost_allocation' THEN b.tenant_organization_id = app_current_organization_id()
                                    ELSE organization_supplied_building(app_current_organization_id(), b.id, billing_cycles.starts_on, billing_cycles.ends_on) END));

            DROP POLICY tenant_scope_invoices ON invoices;
            CREATE POLICY tenant_scope_invoices ON invoices
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = invoices.building_id
                              AND (b.tenant_organization_id = app_current_organization_id()
                                   OR (invoices.billing_mode = 'authorized_meter_billing'
                                       AND invoices.gas_vendor_organization_id = app_current_organization_id()))))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = invoices.building_id
                              AND app_current_organization_id() = CASE invoices.billing_mode
                                    WHEN 'internal_cost_allocation' THEN b.tenant_organization_id
                                    ELSE invoices.gas_vendor_organization_id END));

            DROP POLICY invoice_lines_scope ON invoice_lines;
            CREATE POLICY invoice_lines_scope ON invoice_lines
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = invoice_lines.invoice_id))
              WITH CHECK (invoice_payee_organization_id(invoice_id) = app_current_organization_id());
            SQL);

        foreach (['billing_cycles' => ['building_id', null], 'invoices' => ['building_id', null], 'invoice_lines' => ['invoice_id', 'invoices']] as $table => [$column, $parent]) {
            LifecycleSchema::requirePermission($table, 'billing.manage', ['INSERT', 'UPDATE'], $column, $parent, first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE'], $column, $parent);
        }

        LifecycleSchema::freezeColumns('invoices', [...self::BILLED_COLUMNS, 'meter_reading_id'], editableStatuses: ['draft'], name: 'billed');
        LifecycleSchema::requireChildren('invoices', child: 'invoice_lines', foreignKey: 'invoice_id', whenStatuses: ['approved'], name: 'lines');
        LifecycleSchema::stampWhenStatus('invoices', 'issued_at', ['issued']);
        LifecycleSchema::stampWhenStatus('billing_cycles', 'locked_at', ['locked']);

        foreach (['draft' => ['calculating', 'review'], 'approved' => ['review'], 'issued' => ['approved', 'issued', 'locked']] as $status => $cycleStatuses) {
            LifecycleSchema::requireParentStatus('invoices', parent: 'billing_cycles', foreignKey: 'billing_cycle_id',
                parentStatuses: $cycleStatuses, whenStatuses: [$status], name: "cycle_{$status}");
        }
        foreach (['review' => ['draft', 'approved', 'void'], 'approved' => ['approved', 'void'], 'issued' => [...self::ISSUED, 'void']] as $status => $invoiceStatuses) {
            LifecycleSchema::requireChildrenStatus('billing_cycles', child: 'invoices', foreignKey: 'billing_cycle_id',
                whenStatuses: [$status], childStatuses: $invoiceStatuses, name: "invoices_{$status}");
        }
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_billing_cycles_children_invoices_issued ON billing_cycles;
            DROP TRIGGER IF EXISTS trg_billing_cycles_children_invoices_approved ON billing_cycles;
            DROP TRIGGER IF EXISTS trg_billing_cycles_children_invoices_review ON billing_cycles;
            DROP TRIGGER IF EXISTS trg_invoices_parent_cycle_issued ON invoices;
            DROP TRIGGER IF EXISTS trg_invoices_parent_cycle_approved ON invoices;
            DROP TRIGGER IF EXISTS trg_invoices_parent_cycle_draft ON invoices;
            DROP TRIGGER IF EXISTS trg_billing_cycles_stamp_locked_at ON billing_cycles;
            DROP TRIGGER IF EXISTS trg_invoices_stamp_issued_at ON invoices;
            DROP TRIGGER IF EXISTS trg_invoices_needs_lines ON invoices;
            REVOKE UPDATE (id) ON invoice_lines FROM gasflow_integrity;
            DROP TRIGGER IF EXISTS trg_invoice_lines_feature_module_billing ON invoice_lines;
            DROP TRIGGER IF EXISTS trg_invoices_feature_module_billing ON invoices;
            DROP TRIGGER IF EXISTS trg_billing_cycles_feature_module_billing ON billing_cycles;
            DROP TRIGGER IF EXISTS trg_invoice_lines_0_perm_billing_manage ON invoice_lines;
            DROP TRIGGER IF EXISTS trg_invoices_0_perm_billing_manage ON invoices;
            DROP TRIGGER IF EXISTS trg_billing_cycles_0_perm_billing_manage ON billing_cycles;

            DROP POLICY invoice_lines_scope ON invoice_lines;
            CREATE POLICY invoice_lines_scope ON invoice_lines
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = invoice_lines.invoice_id));
            DROP POLICY tenant_scope_invoices ON invoices;
            CREATE POLICY tenant_scope_invoices ON invoices
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = invoices.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = invoices.building_id));
            DROP POLICY tenant_scope_billing_cycles ON billing_cycles;
            CREATE POLICY tenant_scope_billing_cycles ON billing_cycles
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_cycles.building_id));
            DROP FUNCTION IF EXISTS organization_supplied_building(BIGINT, BIGINT, DATE, DATE);

            DROP TRIGGER IF EXISTS trg_validate_invoice_line_zz_price ON invoice_lines;
            DROP FUNCTION IF EXISTS validate_gas_line_price();
            DROP TRIGGER IF EXISTS trg_validate_invoice_use ON invoices;
            DROP FUNCTION IF EXISTS validate_invoice_use();
            DROP FUNCTION IF EXISTS billable_meter_use(BIGINT, DATE, DATE);

            ALTER TABLE invoice_lines
              DROP CONSTRAINT ex_invoice_lines_gas_days_once,
              DROP CONSTRAINT ck_invoice_lines_gas_charge_total;
            DROP INDEX uq_invoice_cycle_occupancy_segment;
            DROP INDEX uq_invoice_cycle_flat_segment_without_occupancy;
            CREATE UNIQUE INDEX uq_invoice_cycle_occupancy_segment
              ON invoices(billing_cycle_id, meter_occupancy_assignment_id, segment_no) WHERE meter_occupancy_assignment_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_invoice_cycle_flat_segment_without_occupancy
              ON invoices(billing_cycle_id, flat_id, segment_no) WHERE meter_occupancy_assignment_id IS NULL;
            SQL);

        LifecycleSchema::freezeColumns('invoices', self::BILLED_COLUMNS, editableStatuses: ['draft'], name: 'billed');

        DB::unprepared(<<<'SQL'
            DROP INDEX idx_invoices_handover;
            ALTER TABLE invoices DROP CONSTRAINT ck_invoices_issue_days, DROP COLUMN meter_reading_id;
            DELETE FROM status_transitions WHERE entity_name = 'billing_cycles' AND from_code = 'approved' AND to_code = 'review';
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions
              WHERE code IN ('billing.view', 'billing.manage', 'billing_cycle.approve', 'billing_cycle.cancel', 'billing_cycle.lock',
                             'invoice.approve', 'invoice.issue', 'invoice.void'));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code IN ('billing.view', 'billing.manage');
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
