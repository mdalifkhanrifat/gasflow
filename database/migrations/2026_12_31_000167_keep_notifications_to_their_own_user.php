<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Notifications of a user are their own, once per event (Phase 7I-1, design
 * V7.59). Measured before (doc/plan/probe-7i.sql): any member of an
 * organization wrote notifications to others, read theirs and marked them
 * sent, and wrote templates; a recipient without a chosen organization did
 * not see their own; one event was sent twice; and a revoked device kept its
 * push subscription.
 *
 * - A notification to a user is seen and written only as that user, whatever
 *   organization they work in, so a queued job sends it in the context of
 *   its recipient (DatabaseContext::temporarily()). One to a customer stays
 *   with its organization or building.
 * - dedupe_key names what a notification is about: one per user, channel,
 *   event and key. A push needs one, because a queue may run a job twice.
 * - LifecycleSchema::clearWhenStatus(): columns a row does not keep in a
 *   status. A revoked device has no push subscription.
 * - Templates are read by the app, not written, until their page (Phase 10).
 * - The platform's push templates of the two events of Phase 7I (owner,
 *   2026-12-31): the building and what to do, because a locked phone shows
 *   them; no flat, reason or name.
 */
return new class extends Migration
{
    private const MESSAGE = ['organization_id', 'building_id', 'user_id', 'customer_id', 'channel', 'event_code',
        'notification_template_id', 'locale', 'subject', 'message'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION lifecycle_guard_clear_when_status() RETURNS TRIGGER LANGUAGE plpgsql AS $$
            BEGIN
              -- Also under the maintenance override: it only takes away.
              IF NEW.status = ANY (TG_ARGV[1]::TEXT[]) THEN
                NEW := jsonb_populate_record(NEW, (SELECT jsonb_object_agg(c, NULL) FROM unnest(TG_ARGV[0]::TEXT[]) c));
              END IF;
              RETURN NEW;
            END; $$;

            CREATE OR REPLACE FUNCTION lifecycle_clear_when_status(p_table TEXT, p_name TEXT, p_columns TEXT[], p_statuses TEXT[])
            RETURNS VOID LANGUAGE plpgsql AS $$
            DECLARE
              unknown TEXT;
            BEGIN
              IF NOT EXISTS (SELECT 1 FROM lifecycle_entities WHERE entity_name = p_table) THEN
                RAISE EXCEPTION 'Table % is not registered in lifecycle_entities', p_table;
              END IF;
              IF COALESCE(cardinality(p_columns), 0) = 0 OR COALESCE(cardinality(p_statuses), 0) = 0 THEN
                RAISE EXCEPTION 'Name at least one column and one status to clear % by', p_table;
              END IF;
              SELECT c INTO unknown FROM unnest(p_columns) c
               WHERE NOT EXISTS (SELECT 1 FROM information_schema.columns
                                 WHERE table_schema = current_schema() AND table_name = p_table
                                   AND column_name = c AND is_nullable = 'YES')
               LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'Table % has no nullable column %', p_table, unknown;
              END IF;
              SELECT s INTO unknown FROM unnest(p_statuses) s
               WHERE NOT EXISTS (SELECT 1 FROM status_definitions d WHERE d.entity_name = p_table AND d.code = s)
               LIMIT 1;
              IF unknown IS NOT NULL THEN
                RAISE EXCEPTION 'Status % is not defined for %', unknown, p_table;
              END IF;
              IF length('trg_' || p_table || '_clear_' || p_name) > 63 THEN
                RAISE EXCEPTION 'Trigger name for % on % is longer than 63 characters', p_name, p_table;
              END IF;

              EXECUTE format(
                'CREATE OR REPLACE TRIGGER %I BEFORE INSERT OR UPDATE ON %I FOR EACH ROW EXECUTE FUNCTION lifecycle_guard_clear_when_status(%L, %L)',
                'trg_' || p_table || '_clear_' || p_name, p_table, p_columns::TEXT, p_statuses::TEXT
              );
            END; $$;

            -- Declared by migrations only, like the other rules.
            REVOKE EXECUTE ON FUNCTION lifecycle_clear_when_status(TEXT, TEXT, TEXT[], TEXT[]) FROM PUBLIC, gasflow_app, gasflow_maintenance;

            ALTER TABLE notifications
              ADD COLUMN dedupe_key VARCHAR(120),
              ADD CONSTRAINT ck_notifications_push_dedupe CHECK (channel <> 'push' OR user_id IS NULL OR dedupe_key IS NOT NULL);
            CREATE UNIQUE INDEX uq_notifications_user_event ON notifications(user_id, channel, event_code, dedupe_key);

            DROP POLICY notifications_scope ON notifications;
            CREATE POLICY notifications_scope ON notifications
              USING (user_id = app_current_user_id()
                     OR (customer_id IS NOT NULL
                         AND (organization_id = app_current_organization_id()
                              OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = notifications.building_id)))))
              WITH CHECK (user_id = app_current_user_id()
                     OR (customer_id IS NOT NULL
                         AND (organization_id = app_current_organization_id()
                              OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = notifications.building_id)))));

            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (false);

            -- The owner writes them past the policy, which binds it too.
            ALTER TABLE notification_templates NO FORCE ROW LEVEL SECURITY;
            INSERT INTO notification_templates(event_code, channel, locale, subject, body) VALUES
              ('reading_period.collecting', 'push', 'bn', 'মিটার পড়ার সময়', '{building}: {first} থেকে {last} পর্যন্ত মিটার পড়ুন।'),
              ('reading_period.collecting', 'push', 'en', 'Time to read the meters', '{building}: read the meters from {first} to {last}.'),
              ('meter_reading.returned', 'push', 'bn', 'একটি মিটার আবার পড়ুন', '{building}: একটি রিডিং ফেরত এসেছে। কারণ দেখতে অ্যাপ খুলুন।'),
              ('meter_reading.returned', 'push', 'en', 'Read a meter again', '{building}: a reading was sent back. Open the app to see why.');
            ALTER TABLE notification_templates FORCE ROW LEVEL SECURITY;
            SQL);

        LifecycleSchema::freezeColumns('notifications', [...self::MESSAGE, 'dedupe_key'], editableStatuses: ['queued'], name: 'message');
        LifecycleSchema::clearWhenStatus('user_devices', ['push_provider', 'push_token_encrypted'], ['revoked'], name: 'push');
    }

    /** Fails once a notification was made from one of the templates: what was sent is kept. */
    public function down(): void
    {
        LifecycleSchema::freezeColumns('notifications', self::MESSAGE, editableStatuses: ['queued'], name: 'message');
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS trg_user_devices_clear_push ON user_devices;
            DROP FUNCTION IF EXISTS lifecycle_clear_when_status(TEXT, TEXT, TEXT[], TEXT[]);
            DROP FUNCTION IF EXISTS lifecycle_guard_clear_when_status();

            ALTER TABLE notification_templates DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM notification_templates
              WHERE organization_id IS NULL AND channel = 'push' AND event_code IN ('reading_period.collecting', 'meter_reading.returned');
            ALTER TABLE notification_templates ENABLE TRIGGER trg_00_lifecycle_guard;

            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (organization_id = app_current_organization_id());

            DROP POLICY notifications_scope ON notifications;
            CREATE POLICY notifications_scope ON notifications
              USING (organization_id = app_current_organization_id()
                     OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = notifications.building_id)))
              WITH CHECK (organization_id = app_current_organization_id()
                     OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = notifications.building_id)));

            DROP INDEX uq_notifications_user_event;
            ALTER TABLE notifications DROP CONSTRAINT ck_notifications_push_dedupe, DROP COLUMN dedupe_key;
            SQL);
    }
};
