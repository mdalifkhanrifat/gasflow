<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a building pays GasFlow is the platform's record (owner decision
 * D73-3/4, design V7.37). Measured before: a plain member subscribed the own
 * building, extended its period, swapped its plan, issued and paid its own
 * SaaS invoice; a grantee saw the owner's subscription; the platform saw
 * nothing without a switch.
 *
 * - A subscription is read by the platform (platform.subscription.view, in
 *   any organization or none) and by the building's owner organization
 *   (subscription.view); a grantee of the building never reads it. SaaS
 *   invoices and payments follow their subscription (their policies already
 *   ask for a visible parent).
 * - Subscriptions, SaaS invoices and SaaS payments are written only with
 *   platform.subscription.manage (generic requirePermission()).
 *
 * The permission checks run once per statement (initplans).
 */
return new class extends Migration
{
    private const TABLES = ['building_subscriptions', 'saas_invoices', 'saas_payments'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP POLICY tenant_scope_building_subscriptions ON building_subscriptions;
            CREATE POLICY tenant_scope_building_subscriptions ON building_subscriptions
              USING (
                (SELECT app_current_user_has_permission('platform.subscription.view'))
                OR ((SELECT app_current_user_has_permission('subscription.view'))
                    AND EXISTS (SELECT 1 FROM buildings b
                                 WHERE b.id = building_subscriptions.building_id
                                   AND b.tenant_organization_id = app_current_organization_id()))
              );
            SQL);

        foreach (self::TABLES as $table) {
            LifecycleSchema::requirePermission($table, 'platform.subscription.manage', ['INSERT', 'UPDATE', 'DELETE']);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS trg_{$table}_perm_platform_subscription_manage ON {$table}");
        }

        DB::unprepared(<<<'SQL'
            DROP POLICY tenant_scope_building_subscriptions ON building_subscriptions;
            CREATE POLICY tenant_scope_building_subscriptions ON public.building_subscriptions USING ((EXISTS ( SELECT 1
               FROM public.buildings b
              WHERE (b.id = building_subscriptions.building_id)))) WITH CHECK ((EXISTS ( SELECT 1
               FROM public.buildings b
              WHERE (b.id = building_subscriptions.building_id))));
            SQL);
    }
};
