<?php

/**
 * Writing plans (Phase 5D-1, D73-2, D75): a new plan as a draft with its
 * default features, its name and description in every language, draft ->
 * active -> retired, and default features switched on and off until it
 * retires; only with platform.catalogue.manage. Under row-level security and
 * by the application alone.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\PlanCatalogueReaders as Readers;
use Tests\Support\TestRecords;

dataset('plan write layers', Readers::LAYERS);

/**
 * @return array<string, bool> the plan's default features, enabled by code
 */
function defaultFeaturesOf(string $code): array
{
    return DB::table('plan_feature_templates')
        ->where('saas_plan_id', Readers::planId($code))
        ->orderBy('feature_code')
        ->pluck('enabled', 'feature_code')
        ->map(fn ($enabled): bool => (bool) $enabled)
        ->all();
}

describe('a new plan', function () {
    it('starts as a draft named in both languages, with the chosen default features', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/plans', [
            'code' => 'METER_ONLY',
            'name' => ['en' => 'Meter only', 'bn' => 'শুধু মিটার'],
            'description' => ['en' => 'Readings without billing'],
            'features' => ['module.system_setup'],
        ]);

        // Assert
        $response->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.name', ['bn' => 'শুধু মিটার', 'en' => 'Meter only'])
            ->assertJsonPath('data.description', ['bn' => 'Readings without billing', 'en' => 'Readings without billing']);
        expect(array_filter(defaultFeaturesOf('METER_ONLY')))->toBe(['module.system_setup' => true])
            ->and(count(defaultFeaturesOf('METER_ONLY')))->toBe(DB::table('feature_catalog')->count());
    })->with('plan write layers');

    it('refuses a code already taken', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans', ['code' => 'BILLING_ONLY', 'name' => ['en' => 'Again']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['code']);
    });

    it('refuses a code that is not upper case letters, digits and underscores', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans', ['code' => 'meter-only', 'name' => ['en' => 'Meter only']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['code']);
    });

    it('needs an English name', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans', ['code' => 'METER_ONLY', 'name' => ['bn' => 'শুধু মিটার']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['name.en']);
    });

    it('names a missing field in the user\'s language, not by its key', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans', ['code' => 'METER_ONLY', 'name' => ['bn' => 'শুধু মিটার']]);

        // Assert
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['name.en' => 'ইংরেজি নাম']);
    });

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->postJson('/api/v1/plans', ['code' => 'METER_ONLY', 'name' => ['en' => 'Meter only']]);

        // Assert
        $response->assertForbidden();
    })->with('plan write layers');
});

describe('a plan\'s name and description', function () {
    it('change in both languages, and an empty translation falls back to English', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY', [
            'name' => ['en' => 'Billing', 'bn' => 'বিলিং'],
            'description' => ['en' => 'Customer billing', 'bn' => null],
        ]);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.name', ['bn' => 'বিলিং', 'en' => 'Billing'])
            ->assertJsonPath('data.description', ['bn' => 'Customer billing', 'en' => 'Customer billing']);
    })->with('plan write layers');

    it('are refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY', ['name' => ['en' => 'Billing']]);

        // Assert
        $response->assertForbidden();
    })->with('plan write layers');
});

describe('a plan\'s status', function () {
    it('offers a draft plan', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::plan('METER_ONLY');
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/METER_ONLY/status', ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active');
    })->with('plan write layers');

    it('retires an offered plan whose versions are retired', function (bool $rowLevelSecurity) {
        // Arrange
        $versionId = TestRecords::activePlanVersion(Readers::planId('BILLING_ONLY'));
        DB::table('plan_versions')->where('id', $versionId)->update(['status' => 'retired']);
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/status', ['status' => 'retired']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'retired');
    })->with('plan write layers');

    it('keeps a plan with an offered version', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::activePlanVersion(Readers::planId('BILLING_ONLY'));
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/status', ['status' => 'retired']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.plan_has_offered_versions')]);
    })->with('plan write layers');

    it('never brings a retired plan back', function (bool $rowLevelSecurity) {
        // Arrange
        DB::table('saas_plans')->where('code', 'BILLING_ONLY')->update(['status' => 'retired']);
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/status', ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.plan_status_not_allowed')]);
        $this->getJson('/api/v1/plans/BILLING_ONLY')->assertJsonPath('data.status', 'retired');
    })->with('plan write layers');

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::plan('METER_ONLY', 'active');
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->putJson('/api/v1/plans/METER_ONLY/status', ['status' => 'retired']);

        // Assert
        $response->assertForbidden();
    })->with('plan write layers');
});

describe('a plan\'s default features', function () {
    it('switch on and off', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/templates', ['features' => [
            ['feature' => 'module.gas_supply', 'enabled' => true],
            ['feature' => 'module.billing', 'enabled' => false],
        ]]);

        // Assert
        $response->assertOk();
        expect(defaultFeaturesOf('BILLING_ONLY'))->toMatchArray(['module.billing' => false, 'module.gas_supply' => true, 'module.system_setup' => false]);
    })->with('plan write layers');

    it('stay as they were once the plan is retired', function (bool $rowLevelSecurity) {
        // Arrange
        DB::table('saas_plans')->where('code', 'BILLING_ONLY')->update(['status' => 'retired']);
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/templates', ['features' => [['feature' => 'module.gas_supply', 'enabled' => true]]]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['features' => __('subscriptions.plan_retired')]);
        $templates = $this->getJson('/api/v1/plans/BILLING_ONLY')->json('data.templates');
        expect(array_column($templates, 'enabled', 'feature')['module.gas_supply'])->toBeFalse();
    })->with('plan write layers');

    it('refuse a feature outside the catalogue', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/templates', ['features' => [['feature' => 'module.unknown', 'enabled' => true]]]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['features.0.feature']);
    });

    it('are refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->putJson('/api/v1/plans/BILLING_ONLY/templates', ['features' => [['feature' => 'module.gas_supply', 'enabled' => true]]]);

        // Assert
        $response->assertForbidden();
    })->with('plan write layers');
});
