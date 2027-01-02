<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Messages to the customers of a gas vendor by SMS and email (Phase 10C-1,
 * design V7.79; owner, 2027-01-02): when a bill is issued and when money is
 * received. Measured before: an SMS to a customer without a phone, and the
 * same one twice, were both accepted, and a phone was any text.
 *
 * - A message may be about an invoice or a payment: then it goes to its
 *   customer, for the organization that collects it, once per event and
 *   channel, and says where it was sent.
 * - customer_contact(invoice, payment): where the customer is reached, only
 *   for that organization, which cannot read the customers of the building's
 *   owner.
 * - A customer's phone is a Bangladeshi mobile number, 01XXXXXXXXX.
 * - organizations.customer_messages: what the organization sends, by event
 *   and channel; both events by both channels at first.
 */
return new class extends Migration
{
    private const array MESSAGE = ['organization_id', 'building_id', 'user_id', 'customer_id', 'channel', 'event_code',
        'notification_template_id', 'locale', 'subject', 'message', 'dedupe_key'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE customers ADD CONSTRAINT ck_customers_phone CHECK (phone ~ '^01[3-9][0-9]{8}$');

            ALTER TABLE organizations
              ADD COLUMN customer_messages JSONB NOT NULL
                DEFAULT '["invoice.issued:sms", "invoice.issued:email", "payment.received:sms", "payment.received:email"]',
              ADD CONSTRAINT ck_organizations_customer_messages CHECK (jsonb_typeof(customer_messages) = 'array'
                AND customer_messages <@ '["invoice.issued:sms", "invoice.issued:email", "payment.received:sms", "payment.received:email"]');

            ALTER TABLE notifications
              ADD COLUMN invoice_id BIGINT REFERENCES invoices(id),
              ADD COLUMN payment_id BIGINT REFERENCES payments(id),
              ADD COLUMN recipient VARCHAR(190),
              ADD CONSTRAINT ck_notifications_about CHECK (num_nonnulls(invoice_id, payment_id) = 0
                OR (num_nonnulls(invoice_id, payment_id) = 1 AND customer_id IS NOT NULL AND organization_id IS NOT NULL
                    AND recipient IS NOT NULL AND channel IN ('sms', 'email')));
            CREATE UNIQUE INDEX uq_notifications_invoice_event ON notifications(invoice_id, channel, event_code) WHERE invoice_id IS NOT NULL;
            CREATE UNIQUE INDEX uq_notifications_payment_event ON notifications(payment_id, channel, event_code) WHERE payment_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION validate_notification_about() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              IF NEW.invoice_id IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM invoices i WHERE i.id = NEW.invoice_id AND i.customer_id = NEW.customer_id AND i.gas_vendor_organization_id = NEW.organization_id) THEN
                RAISE EXCEPTION 'A message about invoice % goes to its customer, from the organization that collects it', NEW.invoice_id;
              END IF;
              IF NEW.payment_id IS NOT NULL AND NOT EXISTS (
                   SELECT 1 FROM payments p WHERE p.id = NEW.payment_id AND p.customer_id = NEW.customer_id AND p.payee_organization_id = NEW.organization_id) THEN
                RAISE EXCEPTION 'A message about payment % goes to its customer, from the organization that received it', NEW.payment_id;
              END IF;
              IF EXISTS (SELECT 1 FROM notification_templates t WHERE t.id = NEW.notification_template_id AND t.organization_id <> NEW.organization_id) THEN
                RAISE EXCEPTION 'Template % belongs to another organization, which this notification may not use', NEW.notification_template_id;
              END IF;
              RETURN NEW;
            END; $$;
            SELECT adopt_integrity_check('validate_notification_about()');
            CREATE TRIGGER trg_notifications_about BEFORE INSERT OR UPDATE OF invoice_id, payment_id, customer_id, organization_id, notification_template_id ON notifications
            FOR EACH ROW WHEN (NEW.invoice_id IS NOT NULL OR NEW.payment_id IS NOT NULL) EXECUTE FUNCTION validate_notification_about();

            -- The customer of a bill or payment is often the building owner's: the rule above is the one that counts then.
            DROP TRIGGER trg_notifications_scope ON notifications;
            CREATE TRIGGER trg_notifications_scope BEFORE INSERT OR UPDATE OF organization_id, building_id, user_id, customer_id, notification_template_id, invoice_id, payment_id ON notifications
            FOR EACH ROW WHEN (NEW.invoice_id IS NULL AND NEW.payment_id IS NULL) EXECUTE FUNCTION validate_notification_scope();

            CREATE OR REPLACE FUNCTION customer_contact(p_invoice_id BIGINT, p_payment_id BIGINT)
            RETURNS TABLE (customer_id BIGINT, phone TEXT, email TEXT, locale TEXT) LANGUAGE sql STABLE AS $$
              SELECT c.id, c.phone::TEXT, c.email::TEXT, c.preferred_locale::TEXT
                FROM customers c
               WHERE NOT c.is_deleted
                 AND (EXISTS (SELECT 1 FROM invoices i WHERE i.id = p_invoice_id AND i.customer_id = c.id AND i.gas_vendor_organization_id = app_current_organization_id())
                      OR EXISTS (SELECT 1 FROM payments p WHERE p.id = p_payment_id AND p.customer_id = c.id AND p.payee_organization_id = app_current_organization_id()))
            $$;
            REVOKE EXECUTE ON FUNCTION customer_contact(BIGINT, BIGINT) FROM PUBLIC, gasflow_maintenance;
            GRANT EXECUTE ON FUNCTION customer_contact(BIGINT, BIGINT) TO gasflow_app;
            SELECT adopt_integrity_lookup('customer_contact(bigint, bigint)');

            -- The owner writes them past the policy, which binds it too.
            ALTER TABLE notification_templates NO FORCE ROW LEVEL SECURITY;
            INSERT INTO notification_templates(event_code, channel, locale, subject, body) VALUES
              ('invoice.issued', 'sms', 'bn', NULL, '{vendor}: {month} গ্যাস বিল বাকি {due} টাকা, শেষ তারিখ {due_day}'),
              ('invoice.issued', 'sms', 'en', NULL, '{vendor}: BDT {due} is due on your gas bill of {month}. Pay by {due_day}.'),
              ('invoice.issued', 'email', 'bn', '{month} মাসের গ্যাস বিল', '{customer}, {month} মাসের গ্যাস বিল তৈরি হয়েছে। বিল নম্বর {invoice}, মোট {total} টাকা, বাকি {due} টাকা। শেষ তারিখ {due_day}।'),
              ('invoice.issued', 'email', 'en', 'Your gas bill of {month}', '{customer}, your gas bill of {month} is ready. Invoice {invoice}, BDT {total} in total, BDT {due} still due. Pay by {due_day}.'),
              ('payment.received', 'sms', 'bn', NULL, '{vendor}: {amount} টাকা পেয়েছি, {day}। রসিদ {receipt}'),
              ('payment.received', 'sms', 'en', NULL, '{vendor}: we received BDT {amount} on {day}. Receipt {receipt}.'),
              ('payment.received', 'email', 'bn', '{amount} টাকা পেয়েছি', '{customer}, {day} তারিখে আপনার {amount} টাকা পেয়েছি। রসিদ নম্বর {receipt}। ধন্যবাদ।'),
              ('payment.received', 'email', 'en', 'We received BDT {amount}', '{customer}, we received BDT {amount} from you on {day}. Receipt {receipt}. Thank you.');
            ALTER TABLE notification_templates FORCE ROW LEVEL SECURITY;
            SQL);

        LifecycleSchema::freezeColumns('notifications', [...self::MESSAGE, 'invoice_id', 'payment_id', 'recipient'], editableStatuses: ['queued'], name: 'message');
    }

    /** Fails once a message was made from one of the templates: what was sent is kept. */
    public function down(): void
    {
        LifecycleSchema::freezeColumns('notifications', self::MESSAGE, editableStatuses: ['queued'], name: 'message');
        DB::unprepared(<<<'SQL'
            ALTER TABLE notification_templates DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM notification_templates WHERE organization_id IS NULL AND event_code IN ('invoice.issued', 'payment.received');
            ALTER TABLE notification_templates ENABLE TRIGGER trg_00_lifecycle_guard;

            DROP FUNCTION customer_contact(BIGINT, BIGINT);
            DROP TRIGGER trg_notifications_scope ON notifications;
            CREATE TRIGGER trg_notifications_scope BEFORE INSERT OR UPDATE OF organization_id, building_id, user_id, customer_id, notification_template_id ON notifications
            FOR EACH ROW EXECUTE FUNCTION validate_notification_scope();
            DROP TRIGGER trg_notifications_about ON notifications;
            DROP FUNCTION validate_notification_about();
            ALTER TABLE notifications DROP COLUMN invoice_id, DROP COLUMN payment_id, DROP COLUMN recipient;
            ALTER TABLE organizations DROP COLUMN customer_messages;
            ALTER TABLE customers DROP CONSTRAINT ck_customers_phone;
            SQL);
    }
};
