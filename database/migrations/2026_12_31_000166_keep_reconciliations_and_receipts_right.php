<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reconciliations that add up, and receipts only their vendor sees (Phase
 * 7G-2, design V7.58). Measured before (doc/plan/probe-7g.sql): a
 * reconciliation was made of an open period, with made-up totals or a main
 * meter nobody read, decided without a reason or in another's name, and once
 * rejected never made again; any member wrote and verified a gas supply
 * receipt, dated in the future, in another's name, without the feature, and
 * everyone who saw the building saw what its vendor paid.
 *
 * - A reconciliation belongs to an approved or locked period. Its totals are
 *   the approved consumption of its main meter and of every other meter that
 *   is not a main meter, common area too (owner, 2026-12-27).
 * - Adjusting or rejecting one needs a note. Who decided, and when, is
 *   stamped. A rejected one leaves room for a new one.
 * - Receipts are seen and written only in the context of their vendor
 *   organization (owner, 2026-12-27), with gas_supply.record, in a building
 *   that has module.gas_supply, and not dated after the building's today.
 *   recorded_by is the user who recorded it.
 * - A vendor assignment with receipts cannot be cancelled, also by the
 *   building's owner, who does not see them.
 *
 * Left to the API: the 5% limit and several main meters in one building
 * (7G-3); who verifies and cancels, and never one's own receipt (7G-4).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('gas_supply.view',   'See the gas the organization bought for a building and what it paid'),
              ('gas_supply.record', 'Enter and record gas supply receipts');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      ARRAY['gas_supply.view']),
                ('organization.admin',        ARRAY['gas_supply.view', 'gas_supply.record', 'gas_supply.verify', 'gas_supply.cancel']),
                ('organization.vendor_staff', ARRAY['gas_supply.view']),
                ('building.manager',          ARRAY['gas_supply.view', 'gas_supply.record'])
              ) AS v(role_code, permission_codes)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = ANY (v.permission_codes);

            ALTER TABLE meter_reconciliations
              DROP CONSTRAINT meter_reconciliations_building_id_reading_period_id_unique,
              ADD CONSTRAINT ck_meter_reconciliations_reason
                CHECK (status NOT IN ('adjusted', 'rejected') OR btrim(COALESCE(resolution_note, '')) <> '');
            CREATE UNIQUE INDEX uq_meter_reconciliation_period
              ON meter_reconciliations(building_id, reading_period_id) WHERE status <> 'rejected';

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

            CREATE TRIGGER trg_meter_reconciliations_values
              BEFORE INSERT OR UPDATE OF main_consumption, submeter_total
              ON meter_reconciliations FOR EACH ROW EXECUTE FUNCTION meter_reconciliation_guard_values();

            DROP POLICY tenant_scope_gas_supply_receipts ON gas_supply_receipts;
            CREATE POLICY tenant_scope_gas_supply_receipts ON gas_supply_receipts
              USING (vendor_organization_id = app_current_organization_id()
                     AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = gas_supply_receipts.building_id))
              WITH CHECK (vendor_organization_id = app_current_organization_id()
                     AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = gas_supply_receipts.building_id));

            -- Same check as V7.23, and never after today in the building.
            CREATE OR REPLACE FUNCTION validate_gas_supply_receipt_date() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              assignment RECORD;
              today DATE;
            BEGIN
              SELECT valid_from, valid_to INTO assignment FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
              -- A missing assignment is reported by its foreign key.
              IF FOUND AND (NEW.supply_date < assignment.valid_from
                            OR (assignment.valid_to IS NOT NULL AND NEW.supply_date > assignment.valid_to)) THEN
                RAISE EXCEPTION 'Gas supply % on % is outside its vendor assignment (% to %)',
                  NEW.supply_no, NEW.supply_date, assignment.valid_from, COALESCE(assignment.valid_to::text, 'open');
              END IF;
              SELECT (now() AT TIME ZONE timezone)::date INTO today FROM buildings WHERE id = NEW.building_id;
              IF NEW.supply_date > today AND NOT lifecycle_override_active() THEN
                RAISE EXCEPTION 'Gas supply % on % is in the future (today is %)', NEW.supply_no, NEW.supply_date, today;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_gas_supply_receipt_date()');
            SQL);

        LifecycleSchema::requireParentStatus('meter_reconciliations', parent: 'reading_periods', foreignKey: 'reading_period_id',
            parentStatuses: ['approved', 'locked'], name: 'period');
        LifecycleSchema::stampActorWhenStatus('meter_reconciliations', 'reviewed_by', ['accepted', 'adjusted', 'rejected']);
        LifecycleSchema::stampWhenStatus('meter_reconciliations', 'reviewed_at', ['accepted', 'adjusted', 'rejected']);

        LifecycleSchema::requirePermission('gas_supply_receipts', 'gas_supply.record', ['INSERT', 'UPDATE'], 'building_id', first: true);
        LifecycleSchema::requireFeature('gas_supply_receipts', 'module.gas_supply', ['INSERT', 'UPDATE']);
        LifecycleSchema::stampActorWhenStatus('gas_supply_receipts', 'recorded_by', ['recorded']);
        LifecycleSchema::freezeColumns('gas_supply_receipts', ['recorded_by'], editableStatuses: ['draft'], name: 'recorder');
        LifecycleSchema::requireChildrenStatus('building_vendor_assignments', child: 'gas_supply_receipts',
            foreignKey: 'building_vendor_assignment_id', whenStatuses: ['cancelled'], childStatuses: ['cancelled'], name: 'receipts');
    }

    /** The roles and the catalogue as V7.52 left them (see 000159 for the lifecycle guard). */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_children_receipts ON building_vendor_assignments;
            DROP TRIGGER IF EXISTS trg_gas_supply_receipts_freeze_recorder ON gas_supply_receipts;
            DROP TRIGGER IF EXISTS trg_gas_supply_receipts_stamp_recorded_by ON gas_supply_receipts;
            DROP TRIGGER IF EXISTS trg_gas_supply_receipts_feature_module_gas_supply ON gas_supply_receipts;
            DROP TRIGGER IF EXISTS trg_gas_supply_receipts_0_perm_gas_supply_record ON gas_supply_receipts;
            DROP TRIGGER IF EXISTS trg_meter_reconciliations_stamp_reviewed_at ON meter_reconciliations;
            DROP TRIGGER IF EXISTS trg_meter_reconciliations_stamp_reviewed_by ON meter_reconciliations;
            DROP TRIGGER IF EXISTS trg_meter_reconciliations_parent_period ON meter_reconciliations;
            DROP TRIGGER IF EXISTS trg_meter_reconciliations_values ON meter_reconciliations;
            DROP FUNCTION IF EXISTS meter_reconciliation_guard_values();

            CREATE OR REPLACE FUNCTION validate_gas_supply_receipt_date() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE assignment RECORD;
            BEGIN
              SELECT valid_from, valid_to INTO assignment FROM building_vendor_assignments WHERE id = NEW.building_vendor_assignment_id;
              -- A missing assignment is reported by its foreign key.
              IF FOUND AND (NEW.supply_date < assignment.valid_from
                            OR (assignment.valid_to IS NOT NULL AND NEW.supply_date > assignment.valid_to)) THEN
                RAISE EXCEPTION 'Gas supply % on % is outside its vendor assignment (% to %)',
                  NEW.supply_no, NEW.supply_date, assignment.valid_from, COALESCE(assignment.valid_to::text, 'open');
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_gas_supply_receipt_date()');

            DROP POLICY tenant_scope_gas_supply_receipts ON gas_supply_receipts;
            CREATE POLICY tenant_scope_gas_supply_receipts ON gas_supply_receipts
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = gas_supply_receipts.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = gas_supply_receipts.building_id));

            DROP INDEX uq_meter_reconciliation_period;
            ALTER TABLE meter_reconciliations
              DROP CONSTRAINT ck_meter_reconciliations_reason,
              ADD CONSTRAINT meter_reconciliations_building_id_reading_period_id_unique UNIQUE (building_id, reading_period_id);

            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions
              WHERE code IN ('gas_supply.view', 'gas_supply.record', 'gas_supply.verify', 'gas_supply.cancel'));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code IN ('gas_supply.view', 'gas_supply.record');
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
