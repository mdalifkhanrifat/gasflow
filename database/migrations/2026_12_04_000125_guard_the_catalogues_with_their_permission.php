<?php

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Who changes the shared catalogues (owner decision D73-1, design V7.36).
 * Measured before: a member without any role added a SaaS plan, priced an
 * active plan version at 1, added meter types and payment methods, switched
 * a module on in every package and rewrote the driver class of a payment
 * provider.
 *
 * - Features and integration providers name code (the entitlement checks,
 *   the driver the application runs): nobody adds or removes one at runtime,
 *   and their codes, module, limitability, type, driver and capabilities
 *   are frozen. The platform may still reword them and switch them off
 *   (deactivation stops new use; history keeps its references, so they are
 *   never hidden either).
 * - Plans, plan versions, plan features, the default feature sets, meter
 *   types and payment methods are written only with platform.catalogue.manage
 *   (generic requirePermission()); their codes are frozen from the first
 *   write, names and translations stay editable. What a sold plan version
 *   may still change comes with its own rules.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array GUARDED = [
        'saas_plans', 'plan_versions', 'plan_features', 'plan_feature_templates', 'meter_type_catalog', 'payment_method_catalog',
    ];

    /** @var array<string, list<string>> */
    private const array CODES = [
        'feature_catalog' => ['feature_code', 'module_code', 'is_limitable'],
        'integration_providers' => ['code', 'provider_type', 'driver_class', 'capabilities'],
        'saas_plans' => ['code'],
        'plan_feature_templates' => ['saas_plan_id', 'feature_code'],
        'meter_type_catalog' => ['code'],
        'payment_method_catalog' => ['code', 'method_type'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE INSERT, DELETE, TRUNCATE ON feature_catalog, integration_providers FROM gasflow_app, gasflow_maintenance;
            UPDATE lifecycle_entities SET soft_delete_policy = 'protected'
             WHERE entity_name IN ('feature_catalog', 'integration_providers');
            SQL);

        LifecycleSchema::requirePermission('feature_catalog', 'platform.catalogue.manage', ['UPDATE']);
        LifecycleSchema::requirePermission('integration_providers', 'platform.catalogue.manage', ['UPDATE']);
        foreach (self::GUARDED as $table) {
            LifecycleSchema::requirePermission($table, 'platform.catalogue.manage', ['INSERT', 'UPDATE', 'DELETE']);
        }
        foreach (self::CODES as $table => $columns) {
            LifecycleSchema::freezeColumns($table, $columns, editableStatuses: [], name: 'code');
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CODES) as $table) {
            DB::statement("DROP TRIGGER IF EXISTS trg_{$table}_freeze_code ON {$table}");
        }
        foreach (['feature_catalog', 'integration_providers', ...self::GUARDED] as $table) {
            DB::statement("DROP TRIGGER IF EXISTS trg_{$table}_perm_platform_catalogue_manage ON {$table}");
        }
        DB::unprepared(<<<'SQL'
            UPDATE lifecycle_entities SET soft_delete_policy = 'allowed'
             WHERE entity_name IN ('feature_catalog', 'integration_providers');
            GRANT INSERT, DELETE ON feature_catalog, integration_providers TO gasflow_app, gasflow_maintenance;
            SQL);
    }
};
