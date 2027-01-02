<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The accounts that take online payments (Phase 10D, design V7.82; owner,
 * 2027-01-02). Measured before: staff without any permission wrote a
 * gateway, in production too, and its secrets as plain text.
 *
 * - payment_gateway.manage, of an organization's administrator: writes the
 *   gateways of that organization, in the sandbox only until payments were
 *   accepted there (Phase 10E). Gateways of a building wait for a use.
 * - Secrets are stored encrypted, or not at all.
 * - A gateway stays of its organization, provider and environment: what was
 *   paid through it names it.
 * - SMS accounts are written by nobody until there is a provider to send by.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO permissions(code, description) VALUES ('payment_gateway.manage', 'Set up the accounts that take online payments');
            INSERT INTO role_permissions(role_id, permission_id)
            SELECT r.id, p.id FROM roles r, permissions p WHERE r.code = 'organization.admin' AND p.code = 'payment_gateway.manage';

            -- What Laravel encrypts starts with {"iv": in base64.
            ALTER TABLE organization_payment_gateways ADD CONSTRAINT ck_organization_payment_gateways_encrypted
              CHECK (credentials_encrypted LIKE 'eyJpdiI6%' AND (webhook_secret_encrypted IS NULL OR webhook_secret_encrypted LIKE 'eyJpdiI6%'));
            ALTER TABLE organization_sms_gateways ADD CONSTRAINT ck_organization_sms_gateways_encrypted CHECK (credentials_encrypted LIKE 'eyJpdiI6%');

            DROP POLICY payment_gateway_config_scope ON organization_payment_gateways;
            CREATE POLICY payment_gateway_config_scope ON organization_payment_gateways
              USING (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_payment_gateways.building_id)))
              WITH CHECK (organization_id = app_current_organization_id() AND environment = 'sandbox'
                AND app_current_user_has_permission('payment_gateway.manage'));

            DROP POLICY sms_gateway_config_scope ON organization_sms_gateways;
            CREATE POLICY sms_gateway_config_scope ON organization_sms_gateways
              USING (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_sms_gateways.building_id)))
              WITH CHECK (false);
            SQL);
        LifecycleSchema::freezeColumns('organization_payment_gateways', ['organization_id', 'building_id', 'provider', 'environment'], editableStatuses: [], name: 'account');
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER trg_organization_payment_gateways_freeze_account ON organization_payment_gateways;
            DROP POLICY payment_gateway_config_scope ON organization_payment_gateways;
            CREATE POLICY payment_gateway_config_scope ON organization_payment_gateways
              USING (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_payment_gateways.building_id)))
              WITH CHECK (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_payment_gateways.building_id)));
            DROP POLICY sms_gateway_config_scope ON organization_sms_gateways;
            CREATE POLICY sms_gateway_config_scope ON organization_sms_gateways
              USING (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_sms_gateways.building_id)))
              WITH CHECK (organization_id = app_current_organization_id()
                OR (building_id IS NOT NULL AND EXISTS (SELECT 1 FROM buildings b WHERE b.id = organization_sms_gateways.building_id)));
            ALTER TABLE organization_payment_gateways DROP CONSTRAINT ck_organization_payment_gateways_encrypted;
            ALTER TABLE organization_sms_gateways DROP CONSTRAINT ck_organization_sms_gateways_encrypted;
            DELETE FROM role_permissions WHERE permission_id = (SELECT id FROM permissions WHERE code = 'payment_gateway.manage');
            ALTER TABLE permissions DISABLE TRIGGER trg_00_lifecycle_guard;
            DELETE FROM permissions WHERE code = 'payment_gateway.manage';
            ALTER TABLE permissions ENABLE TRIGGER trg_00_lifecycle_guard;
            SQL);
    }
};
