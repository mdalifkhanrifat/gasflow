<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Installation costs paid in installments on the monthly bill (Phase 8E-1,
 * design V7.68; owner, 2027-01-01). Measured before (doc/plan/probe-8e.php):
 * any member of either side wrote and activated an agreement; it named no
 * payee and no flat; a part was billed without a line, by a line of another
 * amount or together with another part, and stayed billed after the bill was
 * void; a bill was issued with an installment line nobody owed.
 *
 * - An agreement is of the gas vendor that wrote it (organization_id), who
 *   collects it, with a customer who lives in the flat. The building's
 *   organization reads it. Its number is unique within the vendor.
 * - Its parts are equal and monthly from start_date, without interest, the
 *   last one with the rounding (installation_schedule()).
 * - A part is tied to its line of a draft bill, of the same vendor, flat,
 *   customer and amount, once it is due in the billed month; it is invoiced
 *   when that bill is issued. Until then a void bill leaves it free again.
 * - A part on a bill is not waived (a credit note corrects the bill), and an
 *   agreement is cancelled once its other parts are waived.
 * - billing.manage writes; who activates, cancels and waives is left to the
 *   API, as for other steps.
 */
return new class extends Migration
{
    private const array PARTIES = ['organization_id', 'building_id', 'flat_id', 'customer_id', 'agreement_no', 'principal_amount', 'currency', 'installment_count', 'start_date'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'organization.admin'
               AND p.code IN ('installation.approve', 'installation.cancel', 'installation.default', 'installation.waive');
            -- A billed part is corrected by a credit note.
            DELETE FROM status_transitions WHERE entity_name = 'installation_installments' AND to_code = 'waived' AND from_code <> 'scheduled';

            ALTER TABLE installation_agreements
              ADD COLUMN organization_id BIGINT NOT NULL REFERENCES organizations(id),
              ADD COLUMN flat_id BIGINT NOT NULL,
              ALTER COLUMN customer_id SET NOT NULL,
              ADD CONSTRAINT fk_installation_agreement_flat FOREIGN KEY (flat_id, building_id) REFERENCES flats(id, building_id),
              DROP CONSTRAINT installation_agreements_agreement_no_unique,
              ADD CONSTRAINT uq_installation_agreement_no UNIQUE (organization_id, agreement_no);
            CREATE INDEX idx_installation_agreements_flat ON installation_agreements (building_id, flat_id);
            CREATE UNIQUE INDEX uq_installation_installments_line ON installation_installments (invoice_line_id) WHERE invoice_line_id IS NOT NULL;

            DROP POLICY tenant_scope_installation_agreements ON installation_agreements;
            CREATE POLICY tenant_scope_installation_agreements ON installation_agreements
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = installation_agreements.building_id
                       AND app_current_organization_id() IN (installation_agreements.organization_id, b.tenant_organization_id)))
              WITH CHECK (organization_id = app_current_organization_id()
                       AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = installation_agreements.building_id));
            DROP POLICY installation_installments_scope ON installation_installments;
            CREATE POLICY installation_installments_scope ON installation_installments
              USING (EXISTS (SELECT 1 FROM installation_agreements a WHERE a.id = installation_installments.installation_agreement_id))
              WITH CHECK (EXISTS (SELECT 1 FROM installation_agreements a WHERE a.id = installation_installments.installation_agreement_id
                                     AND a.organization_id = app_current_organization_id()));

            CREATE OR REPLACE FUNCTION installation_schedule(p_principal NUMERIC, p_parts INTEGER, p_first_due DATE)
            RETURNS TABLE(installment_no INTEGER, due_date DATE, amount NUMERIC) LANGUAGE sql IMMUTABLE AS $$
              SELECT n, (p_first_due + make_interval(months => n - 1))::DATE,
                     CASE WHEN n < p_parts THEN trunc(p_principal / p_parts, 2)
                          ELSE p_principal - (p_parts - 1) * trunc(p_principal / p_parts, 2) END
                FROM generate_series(1, p_parts) n
            $$;
            REVOKE EXECUTE ON FUNCTION installation_schedule(NUMERIC, INTEGER, DATE) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION installation_schedule(NUMERIC, INTEGER, DATE) TO gasflow_app, gasflow_maintenance, gasflow_integrity;

            CREATE OR REPLACE FUNCTION validate_installation_agreement() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE today DATE;
            BEGIN
              IF lifecycle_override_active() OR NEW.status NOT IN ('draft', 'active') OR (TG_OP = 'UPDATE' AND OLD.status <> 'draft') THEN
                RETURN NEW;
              END IF;
              SELECT (now() AT TIME ZONE timezone)::DATE INTO today FROM buildings WHERE id = NEW.building_id;
              IF NOT organization_supplied_building(NEW.organization_id, NEW.building_id, today, 'infinity') THEN
                RAISE EXCEPTION 'Installation agreement % is not of a gas vendor of building %', NEW.agreement_no, NEW.building_id;
              END IF;
              IF NOT EXISTS (SELECT 1 FROM flat_occupancies o WHERE o.flat_id = NEW.flat_id AND o.customer_id = NEW.customer_id
                               AND o.status <> 'cancelled' AND NOT o.is_deleted AND COALESCE(o.valid_to, 'infinity') >= NEW.start_date) THEN
                RAISE EXCEPTION 'The customer of installation agreement % does not live in flat % from % on', NEW.agreement_no, NEW.flat_id, NEW.start_date;
              END IF;
              IF NEW.status = 'active' AND EXISTS (
                SELECT 1 FROM installation_schedule(NEW.principal_amount, NEW.installment_count, NEW.start_date) s
                  FULL JOIN (SELECT * FROM installation_installments i WHERE i.installation_agreement_id = NEW.id AND NOT i.is_deleted) p
                    ON p.installment_no = s.installment_no AND p.due_date = s.due_date AND p.amount = s.amount AND p.status = 'scheduled'
                 WHERE p.id IS NULL OR s.installment_no IS NULL) THEN
                RAISE EXCEPTION 'The parts of installation agreement % are not equal and monthly from %', NEW.agreement_no, NEW.start_date
                  USING HINT = 'Take them from installation_schedule().';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installation_agreement()');
            CREATE TRIGGER trg_validate_installation_agreement BEFORE INSERT OR UPDATE ON installation_agreements
              FOR EACH ROW EXECUTE FUNCTION validate_installation_agreement();

            DROP TRIGGER trg_installation_installments_invoice_line ON installation_installments;
            DROP FUNCTION validate_installment_invoice_line();
            CREATE OR REPLACE FUNCTION validate_installment_bill() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE line RECORD; agreement RECORD; old_bill TEXT;
            BEGIN
              IF lifecycle_override_active() THEN
                RETURN NEW;
              END IF;
              IF NEW.invoice_line_id IS NULL AND NEW.status NOT IN ('scheduled', 'waived') THEN
                RAISE EXCEPTION 'Installment % is % without the invoice line that bills it', NEW.installment_no, NEW.status;
              END IF;
              IF TG_OP = 'UPDATE' THEN
                IF (NEW.invoice_line_id, NEW.status) IS NOT DISTINCT FROM (OLD.invoice_line_id, OLD.status) THEN
                  RETURN NEW;
                END IF;
                PERFORM lock_billing_timeline(NEW.building_id);
                IF OLD.invoice_line_id IS NOT NULL AND (NEW.status = 'waived' OR NEW.invoice_line_id IS DISTINCT FROM OLD.invoice_line_id) THEN
                  SELECT i.invoice_no INTO old_bill FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id
                   WHERE l.id = OLD.invoice_line_id AND i.status NOT IN ('draft', 'void');
                  IF FOUND THEN
                    RAISE EXCEPTION 'Installment % is on invoice %', NEW.installment_no, old_bill USING HINT = 'Correct the bill with a credit note.';
                  END IF;
                END IF;
              END IF;
              IF NEW.invoice_line_id IS NULL OR NEW.status = 'waived' THEN
                RETURN NEW;
              END IF;

              SELECT l.line_type, l.line_total, i.building_id, i.flat_id, i.customer_id, i.status, i.invoice_no, c.ends_on,
                     invoice_payee_organization_id(i.id) AS payee INTO line
                FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id JOIN billing_cycles c ON c.id = i.billing_cycle_id WHERE l.id = NEW.invoice_line_id;
              -- A missing line is reported by its foreign key.
              IF NOT FOUND THEN
                RETURN NEW;
              END IF;
              SELECT organization_id, flat_id, customer_id INTO agreement FROM installation_agreements WHERE id = NEW.installation_agreement_id;
              IF line.line_type <> 'installation_emi' THEN
                RAISE EXCEPTION 'Installment % is billed by an installation_emi line, not a % line', NEW.installment_no, line.line_type;
              END IF;
              IF (line.building_id, line.payee, line.flat_id, line.customer_id)
                 IS DISTINCT FROM (NEW.building_id, agreement.organization_id, agreement.flat_id, agreement.customer_id) THEN
                RAISE EXCEPTION 'Invoice % is not of the vendor, flat and customer of installment %', line.invoice_no, NEW.installment_no;
              END IF;
              IF line.line_total <> NEW.amount THEN
                RAISE EXCEPTION 'Installment % is %, its invoice line %', NEW.installment_no, NEW.amount, line.line_total;
              END IF;
              IF NEW.due_date > line.ends_on THEN
                RAISE EXCEPTION 'Installment % is due on %, after the days of invoice % end on %', NEW.installment_no, NEW.due_date, line.invoice_no, line.ends_on;
              END IF;
              IF NEW.status <> 'scheduled' AND NOT line.status = ANY (invoice_issued_statuses()) THEN
                RAISE EXCEPTION 'Installment % is % once its invoice is issued, not while that is %', NEW.installment_no, NEW.status, line.status;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installment_bill()');
            CREATE TRIGGER trg_validate_installment_bill BEFORE INSERT OR UPDATE ON installation_installments
              FOR EACH ROW EXECUTE FUNCTION validate_installment_bill();

            -- What leaves draft charges only parts that are owed, each at its amount.
            CREATE OR REPLACE FUNCTION validate_invoice_installments() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE loose BIGINT;
            BEGIN
              IF lifecycle_override_active() OR OLD.status <> 'draft' OR NEW.status IN ('draft', 'void') THEN
                RETURN NEW;
              END IF;
              PERFORM lock_billing_timeline(NEW.building_id);
              SELECT l.id INTO loose FROM invoice_lines l
               WHERE l.invoice_id = NEW.id AND l.line_type = 'installation_emi' AND NOT l.is_deleted
                 AND NOT EXISTS (
                   SELECT 1 FROM installation_installments p JOIN installation_agreements a ON a.id = p.installation_agreement_id
                    WHERE p.invoice_line_id = l.id AND p.status = 'scheduled' AND p.amount = l.line_total AND a.status = 'active')
               LIMIT 1;
              IF FOUND THEN
                RAISE EXCEPTION 'Line % of invoice % has no installment that is owed behind it', loose, NEW.invoice_no USING HINT = 'Calculate the bills again.';
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_invoice_installments()');
            CREATE TRIGGER trg_validate_invoice_zz_installments
              BEFORE UPDATE OF status ON invoices FOR EACH ROW EXECUTE FUNCTION validate_invoice_installments();

            -- At COMMIT: the parts on an issued bill are invoiced.
            CREATE OR REPLACE FUNCTION check_installments_invoiced() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NOT lifecycle_override_active() AND EXISTS (
                SELECT 1 FROM installation_installments p JOIN invoice_lines l ON l.id = p.invoice_line_id
                 WHERE l.invoice_id = NEW.id AND p.status = 'scheduled') THEN
                RAISE EXCEPTION 'Invoice % is issued, but an installment on it is not invoiced', NEW.invoice_no;
              END IF;
              RETURN NULL;
            END; $$;
            SELECT adopt_integrity_check('check_installments_invoiced()');
            CREATE CONSTRAINT TRIGGER trg_invoices_installments_invoiced AFTER UPDATE OF status ON invoices
              DEFERRABLE INITIALLY DEFERRED FOR EACH ROW WHEN (NEW.status = 'issued' AND OLD.status = 'approved')
              EXECUTE FUNCTION check_installments_invoiced();
            SQL);

        foreach (['installation_agreements', 'installation_installments'] as $table) {
            LifecycleSchema::requirePermission($table, 'billing.manage', ['INSERT', 'UPDATE'], 'building_id', first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE']);
        }
        LifecycleSchema::stampActorWhenStatus('installation_agreements', 'approved_by', ['active']);
        LifecycleSchema::stampWhenStatus('installation_agreements', 'approved_at', ['active']);
        LifecycleSchema::freezeColumns('installation_agreements', self::PARTIES, editableStatuses: ['draft'], name: 'terms');
        // What was billed is still paid after its agreement is cancelled.
        LifecycleSchema::requireParentStatus('installation_installments', parent: 'installation_agreements', foreignKey: 'installation_agreement_id',
            parentStatuses: ['active', 'defaulted'], whenStatuses: ['invoiced'], name: 'billing');
        LifecycleSchema::requireChildrenStatus('installation_agreements', child: 'installation_installments', foreignKey: 'installation_agreement_id',
            whenStatuses: ['cancelled'], childStatuses: ['waived', 'invoiced', 'partially_paid', 'paid', 'overdue'], name: 'cancellation');
    }

    public function down(): void
    {
        LifecycleSchema::requireParentStatus('installation_installments', parent: 'installation_agreements', foreignKey: 'installation_agreement_id',
            parentStatuses: ['active', 'defaulted', 'completed'], whenStatuses: ['invoiced', 'partially_paid', 'paid', 'overdue'], name: 'billing');
        LifecycleSchema::freezeColumns('installation_agreements', array_values(array_diff(self::PARTIES, ['organization_id', 'flat_id'])),
            editableStatuses: ['draft'], name: 'terms');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_installation_agreements_children_cancellation ON installation_agreements;
            DROP TRIGGER trg_installation_agreements_stamp_approved_at ON installation_agreements;
            DROP TRIGGER trg_installation_agreements_stamp_approved_by ON installation_agreements;
            DROP TRIGGER trg_installation_agreements_feature_module_billing ON installation_agreements;
            DROP TRIGGER trg_installation_agreements_0_perm_billing_manage ON installation_agreements;
            DROP TRIGGER trg_installation_installments_feature_module_billing ON installation_installments;
            DROP TRIGGER trg_installation_installments_0_perm_billing_manage ON installation_installments;
            DROP TRIGGER trg_invoices_installments_invoiced ON invoices;
            DROP FUNCTION check_installments_invoiced();
            DROP TRIGGER trg_validate_invoice_zz_installments ON invoices;
            DROP FUNCTION validate_invoice_installments();
            DROP TRIGGER trg_validate_installment_bill ON installation_installments;
            DROP FUNCTION validate_installment_bill();
            DROP TRIGGER trg_validate_installation_agreement ON installation_agreements;
            DROP FUNCTION validate_installation_agreement();
            DROP FUNCTION installation_schedule(NUMERIC, INTEGER, DATE);

            CREATE OR REPLACE FUNCTION validate_installment_invoice_line() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            DECLARE line RECORD; agreement_customer BIGINT;
            BEGIN
              IF NEW.invoice_line_id IS NULL THEN
                RETURN NEW;
              END IF;
              SELECT l.line_type, i.building_id, i.customer_id INTO line
                FROM invoice_lines l JOIN invoices i ON i.id = l.invoice_id WHERE l.id = NEW.invoice_line_id;
              -- A missing line is reported by its foreign key.
              IF NOT FOUND THEN
                RETURN NEW;
              END IF;
              IF line.line_type <> 'installation_emi' THEN
                RAISE EXCEPTION 'Installment % is billed by an installation_emi line, not a % line', NEW.installment_no, line.line_type;
              END IF;
              IF line.building_id <> NEW.building_id THEN
                RAISE EXCEPTION 'Invoice line % belongs to building %, not to the installment''s building %',
                  NEW.invoice_line_id, line.building_id, NEW.building_id;
              END IF;
              SELECT customer_id INTO agreement_customer FROM installation_agreements WHERE id = NEW.installation_agreement_id;
              IF agreement_customer IS NOT NULL AND agreement_customer <> line.customer_id THEN
                RAISE EXCEPTION 'Invoice line % bills customer %, not the agreement''s customer %',
                  NEW.invoice_line_id, line.customer_id, agreement_customer;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_installment_invoice_line()');
            CREATE TRIGGER trg_installation_installments_invoice_line
              BEFORE INSERT OR UPDATE OF invoice_line_id, building_id, installation_agreement_id ON installation_installments
              FOR EACH ROW EXECUTE FUNCTION validate_installment_invoice_line();

            DROP POLICY installation_installments_scope ON installation_installments;
            CREATE POLICY installation_installments_scope ON installation_installments
              USING (EXISTS (SELECT 1 FROM installation_agreements ia WHERE ia.id = installation_installments.installation_agreement_id));
            DROP POLICY tenant_scope_installation_agreements ON installation_agreements;
            CREATE POLICY tenant_scope_installation_agreements ON installation_agreements
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = installation_agreements.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = installation_agreements.building_id));

            DROP INDEX uq_installation_installments_line;
            DROP INDEX idx_installation_agreements_flat;
            ALTER TABLE installation_agreements
              DROP CONSTRAINT uq_installation_agreement_no,
              ADD CONSTRAINT installation_agreements_agreement_no_unique UNIQUE (agreement_no),
              ALTER COLUMN customer_id DROP NOT NULL,
              DROP CONSTRAINT fk_installation_agreement_flat,
              DROP COLUMN flat_id,
              DROP COLUMN organization_id;

            INSERT INTO status_transitions(entity_name, from_code, to_code, permission_code, requires_reason)
            SELECT 'installation_installments', s, 'waived', 'installation.waive', true FROM unnest(ARRAY['invoiced', 'partially_paid', 'overdue']) s;
            DELETE FROM role_permissions WHERE permission_id IN (
              SELECT id FROM permissions WHERE code IN ('installation.approve', 'installation.cancel', 'installation.default', 'installation.waive'));
            SQL);
    }
};
