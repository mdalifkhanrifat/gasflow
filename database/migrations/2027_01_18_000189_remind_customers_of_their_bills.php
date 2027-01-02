<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reminders to customers about unpaid bills (Phase 10C-3, design V7.81;
 * owner, 2027-01-02): from three days before the due day, and once it has
 * passed; each once per bill and channel. Off until an administrator
 * switches them on: the default of organizations.customer_messages stays.
 *
 * - customer_reminders_due(): what is to be told now in every organization,
 *   as ids. Not a bill issued within those three days, whose customer was
 *   told just then, nor one due more than a week ago, so switching it on
 *   does not write to everybody who ever owed. What failed comes back the
 *   next day; what was sent or cancelled does not.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE organizations DROP CONSTRAINT ck_organizations_customer_messages;
            ALTER TABLE organizations ADD CONSTRAINT ck_organizations_customer_messages CHECK (jsonb_typeof(customer_messages) = 'array'
              AND customer_messages <@ '["invoice.issued:sms", "invoice.issued:email", "invoice.due_soon:sms", "invoice.due_soon:email", "invoice.overdue:sms", "invoice.overdue:email", "payment.received:sms", "payment.received:email"]');

            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (organization_id = app_current_organization_id()
                AND event_code IN ('invoice.issued', 'invoice.due_soon', 'invoice.overdue', 'payment.received') AND channel IN ('sms', 'email')
                AND app_current_user_has_permission('organization.update'));

            ALTER TABLE notification_templates NO FORCE ROW LEVEL SECURITY;
            INSERT INTO notification_templates(event_code, channel, locale, subject, body) VALUES
              ('invoice.due_soon', 'sms', 'bn', NULL, '{vendor}: গ্যাস বিলের {due} টাকা বাকি, শেষ তারিখ {due_day}'),
              ('invoice.due_soon', 'sms', 'en', NULL, '{vendor}: BDT {due} is still due on your gas bill of {month}. Pay by {due_day}.'),
              ('invoice.due_soon', 'email', 'bn', 'মনে করিয়ে দিচ্ছি: {month} মাসের গ্যাস বিল', '{customer}, {month} মাসের গ্যাস বিলের {due} টাকা এখনো বাকি। বিল নম্বর {invoice}। শেষ তারিখ {due_day}।'),
              ('invoice.due_soon', 'email', 'en', 'Reminder: your gas bill of {month}', '{customer}, BDT {due} is still due on your gas bill of {month}. Invoice {invoice}. Pay by {due_day}.'),
              ('invoice.overdue', 'sms', 'bn', NULL, '{vendor}: গ্যাস বিলের {due} টাকা বাকি, {due_day} শেষ তারিখ ছিল'),
              ('invoice.overdue', 'sms', 'en', NULL, '{vendor}: BDT {due} on your gas bill of {month} was due on {due_day}. Please pay it soon.'),
              ('invoice.overdue', 'email', 'bn', '{month} মাসের গ্যাস বিলের শেষ তারিখ পেরিয়েছে', '{customer}, {month} মাসের গ্যাস বিলের {due} টাকা এখনো বাকি। বিল নম্বর {invoice}। শেষ তারিখ ছিল {due_day}। এর মধ্যে টাকা দিয়ে থাকলে এই বার্তা বাদ দিন।'),
              ('invoice.overdue', 'email', 'en', 'Your gas bill of {month} is overdue', '{customer}, BDT {due} is still due on your gas bill of {month}. Invoice {invoice}. It was due on {due_day}. If you have paid since, please ignore this message.');
            ALTER TABLE notification_templates FORCE ROW LEVEL SECURITY;

            -- As of now: what is to be told, by whom; ids only.
            CREATE OR REPLACE FUNCTION customer_reminders_due()
            RETURNS TABLE (invoice_id BIGINT, organization_id BIGINT, event TEXT, channel TEXT) LANGUAGE sql STABLE AS $$
              SELECT i.id, o.id, r.event, c.channel
                FROM invoices i
                JOIN buildings b ON b.id = i.building_id
                JOIN organizations o ON o.id = i.gas_vendor_organization_id AND o.is_active AND NOT o.is_deleted
                JOIN customers k ON k.id = i.customer_id AND NOT k.is_deleted
               CROSS JOIN LATERAL (SELECT (i.due_at AT TIME ZONE b.timezone)::DATE - 3 AS first_day) d
               CROSS JOIN LATERAL (SELECT CASE
                       WHEN i.due_at > now() AND d.first_day <= (now() AT TIME ZONE b.timezone)::DATE
                            AND (i.issued_at AT TIME ZONE b.timezone)::DATE < d.first_day THEN 'invoice.due_soon'
                       WHEN i.due_at <= now() AND i.due_at > now() - INTERVAL '7 days' THEN 'invoice.overdue' END AS event) r
               CROSS JOIN LATERAL (VALUES ('sms', k.phone), ('email', k.email)) AS c(channel, recipient)
               WHERE i.status IN ('issued', 'partially_paid') AND NOT i.is_deleted
                 AND c.recipient IS NOT NULL AND o.customer_messages ? (r.event || ':' || c.channel)
                 AND NOT EXISTS (SELECT 1 FROM notifications n WHERE n.invoice_id = i.id AND n.event_code = r.event AND n.channel = c.channel
                                   AND n.status IN ('sent', 'delivered', 'cancelled'))
               ORDER BY i.id, c.channel
            $$;
            REVOKE EXECUTE ON FUNCTION customer_reminders_due() FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION customer_reminders_due() TO gasflow_app;
            SELECT adopt_integrity_lookup('customer_reminders_due()');
            SQL);
    }

    /** Fails once an organization switched one on or a message was made: what was sent is kept. */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION customer_reminders_due();

            ALTER TABLE notification_templates DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM notification_templates WHERE organization_id IS NULL AND event_code IN ('invoice.due_soon', 'invoice.overdue');
            ALTER TABLE notification_templates ENABLE TRIGGER trg_00_lifecycle_guard;

            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (organization_id = app_current_organization_id()
                AND event_code IN ('invoice.issued', 'payment.received') AND channel IN ('sms', 'email')
                AND app_current_user_has_permission('organization.update'));

            ALTER TABLE organizations DROP CONSTRAINT ck_organizations_customer_messages;
            ALTER TABLE organizations ADD CONSTRAINT ck_organizations_customer_messages CHECK (jsonb_typeof(customer_messages) = 'array'
              AND customer_messages <@ '["invoice.issued:sms", "invoice.issued:email", "payment.received:sms", "payment.received:email"]');
            SQL);
    }
};
