<?php

/**
 * Who changes the shared catalogues (owner decision D73-1, design V7.36):
 * only platform.catalogue.manage writes plans, versions, features, default
 * feature sets, meter types and payment methods; features and integration
 * providers are only reworded or switched off; codes never change.
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * The runtime role acting as an active member without any role, in their
 * own organization.
 */
function actAsCatalogueReader(): void
{
    $organizationId = TestRecords::organization();
    $userId = User::factory()->create()->id;
    TestRecords::membership($organizationId, $userId);
    useAppRole();
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
}

/**
 * The runtime role acting as the platform super admin, outside any
 * organization.
 */
function actAsCatalogueKeeper(): void
{
    useAppRole();
    setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);
}

describe('the guarded catalogues', function () {
    it('are not written without platform.catalogue.manage', function (Closure $write) {
        // Arrange
        $planId = (int) DB::table('saas_plans')->where('code', 'BILLING_ONLY')->value('id');
        $versionId = TestRecords::planVersion($planId);
        actAsCatalogueReader();

        // Act & Assert
        expect(fn () => $write($planId, $versionId))->toThrow(QueryException::class, 'needs permission platform.catalogue.manage');
    })->with([
        'add a plan' => [fn () => DB::table('saas_plans')->insert(['code' => 'FREE', 'name' => 'Free'])],
        'rename a plan' => [fn (int $planId) => DB::table('saas_plans')->where('id', $planId)->update(['name' => 'Cheap'])],
        'add a plan version' => [fn (int $planId) => DB::table('plan_versions')->insert(['saas_plan_id' => $planId, 'version_no' => 9, 'billing_interval' => 'yearly', 'price' => 1, 'effective_from' => '2026-01-01'])],
        'add a plan feature' => [fn (int $planId, int $versionId) => DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'module.billing'])],
        'add a meter type' => [fn () => DB::table('meter_type_catalog')->insert(['code' => 'bulk', 'name' => 'Bulk'])],
        'rename a meter type' => [fn () => DB::table('meter_type_catalog')->where('code', 'main')->update(['name' => 'Big'])],
        'hide a meter type' => [fn () => DB::table('meter_type_catalog')->where('code', 'main')->delete()],
        'add a payment method' => [fn () => DB::table('payment_method_catalog')->insert(['code' => 'rocket', 'name' => 'Rocket', 'method_type' => 'wallet'])],
        'reword a feature' => [fn () => DB::table('feature_catalog')->where('feature_code', 'module.billing')->update(['description' => 'X'])],
        'switch a provider off' => [fn () => DB::table('integration_providers')->where('code', 'bkash')->update(['is_active' => false])],
    ]);

    it('hide drafts and package templates from anyone without platform.catalogue.manage, so nothing changes', function (Closure $write) {
        // Arrange
        $planId = (int) DB::table('saas_plans')->where('code', 'BILLING_ONLY')->value('id');
        $versionId = TestRecords::planVersion($planId);
        actAsCatalogueReader();

        // Act
        $changed = $write($versionId);

        // Assert
        expect($changed)->toBe(0);
    })->with([
        'price a draft plan version' => [fn (int $versionId) => DB::table('plan_versions')->where('id', $versionId)->update(['price' => 1])],
        'switch a module on in a package' => [fn () => DB::table('plan_feature_templates')->where('feature_code', 'module.gas_supply')->update(['enabled' => true])],
    ]);

    it('are maintained by the platform super admin', function (Closure $write, Closure $read, mixed $expected) {
        // Arrange
        actAsCatalogueKeeper();

        // Act
        $write();

        // Assert
        expect($read())->toBe($expected);
    })->with([
        'add a meter type' => [
            fn () => DB::table('meter_type_catalog')->insert(['code' => 'bulk', 'name' => 'Bulk', 'translations' => '{"bn":{"name":"বাল্ক"}}']),
            fn () => DB::table('meter_type_catalog')->where('code', 'bulk')->value('name'),
            'Bulk',
        ],
        'rename a payment method' => [
            fn () => DB::table('payment_method_catalog')->where('code', 'bank')->update(['name' => 'Bank deposit']),
            fn () => DB::table('payment_method_catalog')->where('code', 'bank')->value('name'),
            'Bank deposit',
        ],
        'switch a payment method off' => [
            fn () => DB::table('payment_method_catalog')->where('code', 'other')->update(['is_active' => false]),
            fn () => DB::table('payment_method_catalog')->where('code', 'other')->value('is_active'),
            false,
        ],
        'add a plan' => [
            fn () => DB::table('saas_plans')->insert(['code' => 'ENTERPRISE', 'name' => 'Enterprise']),
            fn () => DB::table('saas_plans')->where('code', 'ENTERPRISE')->count(),
            1,
        ],
        'reword a feature' => [
            fn () => DB::table('feature_catalog')->where('feature_code', 'module.billing')->update(['translations' => '{"bn":{"description":"বিলিং"}}']),
            fn () => DB::table('feature_catalog')->where('feature_code', 'module.billing')->value('translations'),
            '{"bn": {"description": "বিলিং"}}',
        ],
        'switch a provider off' => [
            fn () => DB::table('integration_providers')->where('code', 'nagad')->update(['is_active' => false]),
            fn () => DB::table('integration_providers')->where('code', 'nagad')->value('is_active'),
            false,
        ],
    ]);
});

describe('catalogue codes', function () {
    it('never change, even for the platform', function (Closure $write) {
        // Arrange
        actAsCatalogueKeeper();

        // Act & Assert
        expect($write)->toThrow(QueryException::class, 'can no longer change');
    })->with([
        'plan code' => [fn () => DB::table('saas_plans')->where('code', 'BILLING_ONLY')->update(['code' => 'BILLING'])],
        'package of a default feature' => [fn () => DB::table('plan_feature_templates')->where('feature_code', 'module.billing')->limit(1)->update(['feature_code' => 'reports.advanced'])],
        'meter type code' => [fn () => DB::table('meter_type_catalog')->where('code', 'main')->update(['code' => 'primary'])],
        'payment method code' => [fn () => DB::table('payment_method_catalog')->where('code', 'cash')->update(['code' => 'money'])],
        'payment method type' => [fn () => DB::table('payment_method_catalog')->where('code', 'cash')->update(['method_type' => 'wallet'])],
        'feature module' => [fn () => DB::table('feature_catalog')->where('feature_code', 'module.billing')->update(['module_code' => 'payments'])],
        'feature limitability' => [fn () => DB::table('feature_catalog')->where('feature_code', 'module.billing')->update(['is_limitable' => true])],
        'provider driver' => [fn () => DB::table('integration_providers')->where('code', 'bkash')->update(['driver_class' => 'App\\Evil'])],
        'provider type' => [fn () => DB::table('integration_providers')->where('code', 'bkash')->update(['provider_type' => 'sms'])],
        'provider capabilities' => [fn () => DB::table('integration_providers')->where('code', 'bkash')->update(['capabilities' => '{"payments":true,"payouts":true}'])],
    ]);
});

describe('features and integration providers', function () {
    it('are neither added nor removed at runtime', function (string $statement) {
        // Arrange
        actAsCatalogueKeeper();

        // Act & Assert
        expect(fn () => DB::statement($statement))->toThrow(QueryException::class, 'permission denied for table');
    })->with([
        'add a feature' => "insert into feature_catalog(feature_code, module_code, description) values ('module.x', 'x', 'X')",
        'remove a feature' => "delete from feature_catalog where feature_code = 'reports.advanced'",
        'add a provider' => "insert into integration_providers(code, provider_type, display_name, driver_class) values ('x', 'sms', 'X', 'App\\X')",
        'remove a provider' => "delete from integration_providers where code = 'sms_generic'",
    ]);

    it('are never hidden, only switched off', function (string $table, string $key, string $value) {
        // Arrange
        actAsCatalogueKeeper();

        // Act & Assert
        expect(fn () => DB::table($table)->where($key, $value)->update(['is_deleted' => true, 'deleted_at' => now()]))
            ->toThrow(QueryException::class, 'protected');
    })->with([
        'feature' => ['feature_catalog', 'feature_code', 'reports.advanced'],
        'provider' => ['integration_providers', 'code', 'sms_generic'],
    ]);
});
