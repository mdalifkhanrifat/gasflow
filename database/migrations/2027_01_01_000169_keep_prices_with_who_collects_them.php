<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prices written by the organization that collects them (Phase 8A-1, design
 * V7.61). Measured before (doc/plan/probe-8.sql): any member of the
 * building's owner wrote and approved its vendor's rate, nobody was named as
 * the approver, a charge in force changed its amount or came back after it
 * was retired, and a charge did not say whose it is, so a new gas vendor
 * would have billed the charges of the one before.
 *
 * - Who collects (organization_collects_billing()): the gas vendor of the
 *   building in authorized_meter_billing, its owner in
 *   internal_cost_allocation (D47).
 * - A rate is written only by its vendor; a charge names its collector and
 *   stream, and is seen by that organization and the building's owner; a
 *   billing schedule is written by who collects its stream.
 * - Rates and charges are drafted with tariff.manage, approved with
 *   tariff.approve (left to the API, V7.26), in a building that has
 *   module.billing. The schedule has no draft, so it takes tariff.approve.
 * - Charges move draft → active → retired; what an active one costs is
 *   fixed, and only its last day still changes.
 * - Who approved a rate, and when, is stamped. A vendor assignment with
 *   rates that were not retired cannot be cancelled.
 *
 * building_charge_rules is empty everywhere (nothing wrote it before), so its
 * new columns have no default.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES
              ('tariff.view',   'See the gas rates, charges and billing schedule of a building'),
              ('tariff.manage', 'Draft gas rates and charges');

            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id
              FROM (VALUES
                ('platform.super_admin',      ARRAY['tariff.view']),
                ('organization.admin',        ARRAY['tariff.view', 'tariff.manage', 'tariff.approve']),
                ('organization.vendor_staff', ARRAY['tariff.view']),
                ('building.manager',          ARRAY['tariff.view', 'tariff.manage'])
              ) AS v(role_code, permission_codes)
              JOIN roles r ON r.code = v.role_code
              JOIN permissions p ON p.code = ANY (v.permission_codes);

            -- Whether the organization collects the bills of a stream in a building, today or from a later day.
            CREATE OR REPLACE FUNCTION organization_collects_billing(p_organization_id BIGINT, p_building_id BIGINT, p_billing_mode TEXT)
            RETURNS BOOLEAN LANGUAGE sql STABLE AS $$
              SELECT CASE p_billing_mode
                WHEN 'internal_cost_allocation' THEN EXISTS (
                  SELECT 1 FROM buildings b WHERE b.id = p_building_id AND b.tenant_organization_id = p_organization_id)
                WHEN 'authorized_meter_billing' THEN EXISTS (
                  SELECT 1 FROM building_vendor_assignments a JOIN buildings b ON b.id = a.building_id
                   WHERE a.building_id = p_building_id AND a.vendor_organization_id = p_organization_id
                     AND a.assignment_type = 'gas_vendor' AND a.status IN ('active', 'ended') AND NOT a.is_deleted
                     AND (a.valid_to IS NULL OR a.valid_to >= (now() AT TIME ZONE b.timezone)::date))
                ELSE FALSE END
            $$;
            REVOKE EXECUTE ON FUNCTION organization_collects_billing(BIGINT, BIGINT, TEXT) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION organization_collects_billing(BIGINT, BIGINT, TEXT) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            ALTER TABLE building_charge_rules
              ADD COLUMN organization_id BIGINT NOT NULL REFERENCES organizations(id),
              ADD COLUMN billing_mode VARCHAR(40) NOT NULL,
              ADD CONSTRAINT ck_building_charge_rules_billing_mode
                CHECK (billing_mode IN ('authorized_meter_billing', 'internal_cost_allocation')),
              ALTER COLUMN status SET DEFAULT 'draft',
              DROP CONSTRAINT ex_building_charge_rules_no_overlap,
              ADD CONSTRAINT ex_building_charge_rules_no_overlap
                EXCLUDE USING gist (
                  building_id WITH =,
                  organization_id WITH =,
                  billing_mode WITH =,
                  charge_code WITH =,
                  daterange(effective_from, CASE WHEN effective_to IS NULL THEN NULL ELSE effective_to + 1 END, '[)') WITH &&
                ) WHERE (status = 'active');
            CREATE INDEX idx_building_charge_rules_organization ON building_charge_rules(organization_id);

            UPDATE lifecycle_entities SET enforce_transitions = TRUE, default_status = 'draft' WHERE entity_name = 'building_charge_rules';
            UPDATE status_definitions SET is_initial = FALSE WHERE entity_name = 'building_charge_rules' AND code = 'active';
            INSERT INTO status_transitions(entity_name, from_code, to_code, permission_code, requires_reason) VALUES
              ('building_charge_rules', 'draft',  'active',  'tariff.approve', FALSE),
              ('building_charge_rules', 'draft',  'retired', NULL,             TRUE),
              ('building_charge_rules', 'active', 'retired', 'tariff.approve', TRUE);

            -- A row that names its organization must name the collector; one that does not is written by the collector.
            CREATE OR REPLACE FUNCTION guard_billing_collector() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE
              target JSONB := to_jsonb(NEW);
              names_organization BOOLEAN := target ? 'organization_id';
              caller TEXT := CASE WHEN current_setting('role') = 'none' THEN session_user::TEXT ELSE current_setting('role') END;
              organization BIGINT := CASE WHEN names_organization THEN (target ->> 'organization_id')::BIGINT ELSE app_current_organization_id() END;
            BEGIN
              IF lifecycle_override_active()
                 OR (NOT names_organization
                     AND (caller = (SELECT relowner::regrole::TEXT FROM pg_class WHERE oid = TG_RELID)
                          OR (SELECT rolbypassrls FROM pg_roles WHERE rolname = caller))) THEN
                RETURN NEW;
              END IF;
              IF organization_collects_billing(organization, NEW.building_id, NEW.billing_mode) IS NOT TRUE THEN
                RAISE EXCEPTION '%: organization % does not collect % in building %',
                  TG_TABLE_NAME, COALESCE(organization::TEXT, 'none'), NEW.billing_mode, NEW.building_id
                  USING ERRCODE = 'insufficient_privilege';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('guard_billing_collector()');

            CREATE TRIGGER trg_building_charge_rules_collector
              BEFORE INSERT ON building_charge_rules FOR EACH ROW EXECUTE FUNCTION guard_billing_collector();
            CREATE TRIGGER trg_building_billing_settings_collector
              BEFORE INSERT OR UPDATE ON building_billing_settings FOR EACH ROW EXECUTE FUNCTION guard_billing_collector();

            DROP POLICY tenant_scope_building_charge_rules ON building_charge_rules;
            CREATE POLICY tenant_scope_building_charge_rules ON building_charge_rules
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_charge_rules.building_id
                               AND app_current_organization_id() IN (building_charge_rules.organization_id, b.tenant_organization_id)))
              WITH CHECK (organization_id = app_current_organization_id()
                     AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_charge_rules.building_id));

            DROP POLICY tenant_scope_tariff_versions ON tariff_versions;
            CREATE POLICY tenant_scope_tariff_versions ON tariff_versions
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_versions.building_id))
              WITH CHECK (vendor_organization_id = app_current_organization_id()
                     AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_versions.building_id));
            SQL);

        foreach (['tariff_versions' => 'tariff.manage', 'building_charge_rules' => 'tariff.manage', 'building_billing_settings' => 'tariff.approve'] as $table => $code) {
            LifecycleSchema::requirePermission($table, $code, ['INSERT', 'UPDATE'], 'building_id', first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE']);
        }

        LifecycleSchema::freezeColumns('tariff_versions', ['building_id', 'vendor_organization_id'], editableStatuses: [], name: 'scope');
        LifecycleSchema::stampActorWhenStatus('tariff_versions', 'approved_by', ['approved']);
        LifecycleSchema::stampWhenStatus('tariff_versions', 'approved_at', ['approved']);
        LifecycleSchema::requireChildrenStatus('building_vendor_assignments', child: 'tariff_versions',
            foreignKey: 'building_vendor_assignment_id', whenStatuses: ['cancelled'], childStatuses: ['retired'], name: 'tariffs');

        LifecycleSchema::freezeColumns('building_charge_rules', ['building_id', 'organization_id', 'billing_mode'], editableStatuses: [], name: 'scope');
        LifecycleSchema::freezeColumns('building_charge_rules', ['charge_code', 'name', 'calculation_type', 'amount', 'currency', 'effective_from'],
            editableStatuses: ['draft'], name: 'price');
        LifecycleSchema::freezeColumns('building_charge_rules', ['effective_to'], editableStatuses: ['draft', 'active'], name: 'end');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_building_charge_rules_freeze_end ON building_charge_rules;
            DROP TRIGGER IF EXISTS trg_building_charge_rules_freeze_price ON building_charge_rules;
            DROP TRIGGER IF EXISTS trg_building_charge_rules_freeze_scope ON building_charge_rules;
            DROP TRIGGER IF EXISTS trg_building_vendor_assignments_children_tariffs ON building_vendor_assignments;
            REVOKE UPDATE (id) ON tariff_versions FROM gasflow_integrity;
            DROP TRIGGER IF EXISTS trg_tariff_versions_stamp_approved_at ON tariff_versions;
            DROP TRIGGER IF EXISTS trg_tariff_versions_stamp_approved_by ON tariff_versions;
            DROP TRIGGER IF EXISTS trg_tariff_versions_freeze_scope ON tariff_versions;
            DROP TRIGGER IF EXISTS trg_building_billing_settings_feature_module_billing ON building_billing_settings;
            DROP TRIGGER IF EXISTS trg_building_charge_rules_feature_module_billing ON building_charge_rules;
            DROP TRIGGER IF EXISTS trg_tariff_versions_feature_module_billing ON tariff_versions;
            DROP TRIGGER IF EXISTS trg_building_billing_settings_0_perm_tariff_approve ON building_billing_settings;
            DROP TRIGGER IF EXISTS trg_building_charge_rules_0_perm_tariff_manage ON building_charge_rules;
            DROP TRIGGER IF EXISTS trg_tariff_versions_0_perm_tariff_manage ON tariff_versions;
            DROP TRIGGER IF EXISTS trg_building_billing_settings_collector ON building_billing_settings;
            DROP TRIGGER IF EXISTS trg_building_charge_rules_collector ON building_charge_rules;
            DROP FUNCTION IF EXISTS guard_billing_collector();

            DROP POLICY tenant_scope_tariff_versions ON tariff_versions;
            CREATE POLICY tenant_scope_tariff_versions ON tariff_versions
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_versions.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = tariff_versions.building_id));
            DROP POLICY tenant_scope_building_charge_rules ON building_charge_rules;
            CREATE POLICY tenant_scope_building_charge_rules ON building_charge_rules
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_charge_rules.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = building_charge_rules.building_id));
            DROP FUNCTION IF EXISTS organization_collects_billing(BIGINT, BIGINT, TEXT);

            DELETE FROM status_transitions WHERE entity_name = 'building_charge_rules';
            UPDATE status_definitions SET is_initial = TRUE WHERE entity_name = 'building_charge_rules' AND code = 'active';
            UPDATE lifecycle_entities SET enforce_transitions = FALSE, default_status = 'active' WHERE entity_name = 'building_charge_rules';
            ALTER TABLE building_charge_rules
              DROP CONSTRAINT ex_building_charge_rules_no_overlap,
              DROP COLUMN organization_id,
              DROP COLUMN billing_mode,
              ALTER COLUMN status SET DEFAULT 'active',
              ADD CONSTRAINT ex_building_charge_rules_no_overlap
                EXCLUDE USING gist (
                  building_id WITH =,
                  charge_code WITH =,
                  daterange(effective_from, CASE WHEN effective_to IS NULL THEN NULL ELSE effective_to + 1 END, '[)') WITH &&
                ) WHERE (status = 'active');

            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions
              WHERE code IN ('tariff.view', 'tariff.manage', 'tariff.approve'));
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code IN ('tariff.view', 'tariff.manage');
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
