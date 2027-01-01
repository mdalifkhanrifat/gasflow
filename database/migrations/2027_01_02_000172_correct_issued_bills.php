<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Credit notes and disputes on issued bills (Phase 8C-1, design V7.64).
 * Measured before (doc/plan/probe-8.sql, cases 31–33, 56): nobody was named
 * as the approver of a credit note, a closed dispute was open again, one was
 * resolved without saying how, and the building's owner credited the invoices
 * of its gas vendor.
 *
 * - Who collects an invoice writes its credit notes and disputes
 *   (billing.manage, module.billing); the building's owner reads them, a
 *   vendor only those of its own invoices.
 * - Approving a credit note names who and when; it and voiding one are the
 *   organization admin's.
 * - A dispute is about an issued invoice, one at a time, and ends once:
 *   resolved, rejected or closed (withdrawn), with the answer written down.
 */
return new class extends Migration
{
    private const array ISSUED = ['issued', 'partially_paid', 'paid', 'overdue', 'written_off'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p
             WHERE r.code = 'organization.admin' AND p.code IN ('credit_note.approve', 'credit_note.void');

            DROP POLICY credit_notes_scope ON credit_notes;
            CREATE POLICY credit_notes_scope ON credit_notes
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = credit_notes.invoice_id))
              WITH CHECK (invoice_payee_organization_id(invoice_id) = app_current_organization_id());
            DROP POLICY tenant_scope_billing_disputes ON billing_disputes;
            CREATE POLICY tenant_scope_billing_disputes ON billing_disputes
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = billing_disputes.invoice_id))
              WITH CHECK (invoice_payee_organization_id(invoice_id) = app_current_organization_id());

            CREATE INDEX idx_credit_notes_invoice ON credit_notes(invoice_id);

            INSERT INTO status_transitions(entity_name, from_code, to_code) VALUES
              ('billing_disputes', 'open', 'investigating'),
              ('billing_disputes', 'open', 'resolved'),
              ('billing_disputes', 'open', 'rejected'),
              ('billing_disputes', 'open', 'closed'),
              ('billing_disputes', 'investigating', 'resolved'),
              ('billing_disputes', 'investigating', 'rejected'),
              ('billing_disputes', 'investigating', 'closed');
            UPDATE lifecycle_entities SET enforce_transitions = TRUE WHERE entity_name = 'billing_disputes';
            ALTER TABLE billing_disputes
              ADD CONSTRAINT ck_billing_disputes_category CHECK (category IN ('reading', 'rate', 'charge', 'customer', 'other')),
              ADD CONSTRAINT ck_billing_disputes_answered
                CHECK (status IN ('open', 'investigating') OR (COALESCE(btrim(resolution), '') <> '' AND resolved_at IS NOT NULL));
            CREATE UNIQUE INDEX uq_billing_dispute_one_open ON billing_disputes(invoice_id) WHERE status IN ('open', 'investigating');
            CREATE INDEX idx_billing_disputes_invoice ON billing_disputes(invoice_id);
            SQL);

        foreach (['credit_notes', 'billing_disputes'] as $table) {
            LifecycleSchema::requirePermission($table, 'billing.manage', ['INSERT', 'UPDATE'], 'invoice_id', 'invoices', first: true);
            LifecycleSchema::requireFeature($table, 'module.billing', ['INSERT', 'UPDATE'], 'invoice_id', 'invoices');
        }

        LifecycleSchema::stampWhenStatus('credit_notes', 'approved_at', ['approved']);
        LifecycleSchema::stampActorWhenStatus('credit_notes', 'approved_by', ['approved']);

        LifecycleSchema::requireParentStatus('billing_disputes', parent: 'invoices', foreignKey: 'invoice_id',
            parentStatuses: self::ISSUED, whenStatuses: ['open'], name: 'invoices');
        LifecycleSchema::stampWhenStatus('billing_disputes', 'resolved_at', ['resolved', 'rejected', 'closed']);
        LifecycleSchema::freezeColumns('billing_disputes', ['building_id', 'invoice_id', 'customer_id', 'dispute_no', 'category', 'description', 'resolution', 'resolved_at'],
            editableStatuses: ['open', 'investigating'], name: 'answered');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_billing_disputes_freeze_answered ON billing_disputes;
            DROP TRIGGER IF EXISTS trg_billing_disputes_stamp_resolved_at ON billing_disputes;
            DROP TRIGGER IF EXISTS trg_billing_disputes_parent_invoices ON billing_disputes;
            DROP TRIGGER IF EXISTS trg_credit_notes_stamp_approved_by ON credit_notes;
            DROP TRIGGER IF EXISTS trg_credit_notes_stamp_approved_at ON credit_notes;
            DROP TRIGGER IF EXISTS trg_billing_disputes_feature_module_billing ON billing_disputes;
            DROP TRIGGER IF EXISTS trg_billing_disputes_0_perm_billing_manage ON billing_disputes;
            DROP TRIGGER IF EXISTS trg_credit_notes_feature_module_billing ON credit_notes;
            DROP TRIGGER IF EXISTS trg_credit_notes_0_perm_billing_manage ON credit_notes;

            DROP INDEX idx_billing_disputes_invoice;
            DROP INDEX uq_billing_dispute_one_open;
            ALTER TABLE billing_disputes DROP CONSTRAINT ck_billing_disputes_answered, DROP CONSTRAINT ck_billing_disputes_category;
            UPDATE lifecycle_entities SET enforce_transitions = FALSE WHERE entity_name = 'billing_disputes';
            DELETE FROM status_transitions WHERE entity_name = 'billing_disputes';
            DROP INDEX idx_credit_notes_invoice;

            DROP POLICY tenant_scope_billing_disputes ON billing_disputes;
            CREATE POLICY tenant_scope_billing_disputes ON billing_disputes
              USING (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_disputes.building_id))
              WITH CHECK (EXISTS (SELECT 1 FROM buildings b WHERE b.id = billing_disputes.building_id));
            DROP POLICY credit_notes_scope ON credit_notes;
            CREATE POLICY credit_notes_scope ON credit_notes
              USING (EXISTS (SELECT 1 FROM invoices i WHERE i.id = credit_notes.invoice_id));

            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code IN ('credit_note.approve', 'credit_note.void'));
            SQL);
    }
};
