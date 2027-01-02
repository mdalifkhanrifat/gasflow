<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An organization words its own messages to customers (Phase 10C-2, design
 * V7.80). Until now the app wrote no template at all. Whoever may change the
 * organization (organization.update) now writes its own texts of the
 * customer events by SMS and email; the platform's texts, and those of the
 * push notices, stay out of reach. A text that was used is not changed: a
 * new one is its next version.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (organization_id = app_current_organization_id()
                AND event_code IN ('invoice.issued', 'payment.received') AND channel IN ('sms', 'email')
                AND app_current_user_has_permission('organization.update'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY notification_templates_scope ON notification_templates;
            CREATE POLICY notification_templates_scope ON notification_templates
              USING (organization_id IS NULL OR organization_id = app_current_organization_id())
              WITH CHECK (false);
            SQL);
    }
};
