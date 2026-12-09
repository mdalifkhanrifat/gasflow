<?php

/**
 * Reading the plan catalogue (Phase 5D-1, D75-4, D75-7): offered and
 * retired plans, their versions and features for any signed-in user; drafts
 * and default feature templates only for a catalogue manager; running
 * subscriber counts only for the platform. Names come in every supported
 * language. Under row-level security and by the application alone.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\PlanCatalogueReaders as Readers;
use Tests\Support\TestRecords;

dataset('plan catalogue layers', Readers::LAYERS);

/**
 * @return array<string, array<string, mixed>> the listed plans by code
 */
function listedPlans(): array
{
    $plans = test()->getJson('/api/v1/plans')->assertOk()->json('data');

    return array_column($plans, null, 'code');
}

describe('the plan list', function () {
    it('shows an organization admin the offered plans and versions, without drafts, templates or counts', function (bool $rowLevelSecurity) {
        // Arrange
        $planId = Readers::planId('BILLING_ONLY');
        TestRecords::activePlanVersion($planId, '2026-01-01', ['module.billing']);
        TestRecords::planVersion($planId, '2026-01-01', ['billing_interval' => 'yearly']);
        Readers::plan('DRAFT_PLAN');
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $plans = listedPlans();

        // Assert
        expect(array_keys($plans))->toBe(['SYSTEM_SUPPLY_BILLING', 'SUPPLY_BILLING', 'SYSTEM_BILLING', 'BILLING_ONLY'])
            ->and(array_column($plans['BILLING_ONLY']['versions'], 'billing_interval'))->toBe(['monthly'])
            ->and($plans['BILLING_ONLY']['versions'][0]['features'])->toBe([['feature' => 'module.billing', 'enabled' => true, 'limit' => null]])
            ->and($plans['BILLING_ONLY'])->not->toHaveKeys(['templates', 'running_subscriptions'])
            ->and($plans['BILLING_ONLY']['versions'][0])->not->toHaveKey('running_subscriptions');
    })->with('plan catalogue layers');

    it('shows the platform drafts, default features and running subscribers', function (bool $rowLevelSecurity) {
        // Arrange
        $planId = Readers::planId('BILLING_ONLY');
        $versionId = TestRecords::activePlanVersion($planId, '2026-01-01', ['module.billing']);
        TestRecords::buildingSubscription(['plan_version_id' => $versionId]);
        TestRecords::buildingSubscription(['plan_version_id' => $versionId]);
        TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'status' => 'cancelled']);
        TestRecords::planVersion($planId, '2026-01-01', ['billing_interval' => 'yearly']);
        Readers::plan('DRAFT_PLAN');
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $plans = listedPlans();

        // Assert
        expect(array_keys($plans))->toContain('DRAFT_PLAN')
            ->and(array_column($plans['BILLING_ONLY']['versions'], 'status', 'billing_interval'))->toBe(['monthly' => 'active', 'yearly' => 'draft'])
            ->and(array_column($plans['BILLING_ONLY']['versions'], 'running_subscriptions'))->toBe([2, 0])
            ->and($plans['BILLING_ONLY']['running_subscriptions'])->toBe(2)
            ->and(array_column($plans['BILLING_ONLY']['templates'], 'enabled', 'feature'))->toMatchArray([
                'module.billing' => true, 'module.gas_supply' => false, 'module.system_setup' => false,
            ]);
    })->with('plan catalogue layers');

    it('lists the versions of an interval newest first', function () {
        // Arrange
        $planId = Readers::planId('BILLING_ONLY');
        TestRecords::activePlanVersion($planId, '2026-01-01', overrides: ['effective_to' => '2026-05-31']);
        TestRecords::activePlanVersion($planId, '2026-06-01');
        Readers::signIn(Readers::platformStaff());

        // Act
        $versions = listedPlans()['BILLING_ONLY']['versions'];

        // Assert
        expect(array_column($versions, 'version_no'))->toBe([2, 1])
            ->and(array_column($versions, 'effective_to'))->toBe([null, '2026-05-31']);
    });

    it('names each plan in English and Bangla', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $plan = listedPlans()['BILLING_ONLY'];

        // Assert
        expect($plan['name'])->toBe(['bn' => 'শুধু বিলিং', 'en' => 'Billing Only'])
            ->and($plan['description']['bn'])->toBe('শুধু গ্রাহক বিলিং মডিউল');
    });

    it('is refused to a guest', function () {
        // Arrange: nobody signed in

        // Act
        $response = $this->getJson('/api/v1/plans');

        // Assert
        $response->assertUnauthorized();
    });
});

describe('one plan', function () {
    it('is found by its code', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->getJson('/api/v1/plans/SUPPLY_BILLING');

        // Assert
        $response->assertOk()->assertJsonPath('data.code', 'SUPPLY_BILLING')->assertJsonPath('data.status', 'active');
    })->with('plan catalogue layers');

    it('is not found as a draft by an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::plan('DRAFT_PLAN');
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->getJson('/api/v1/plans/DRAFT_PLAN');

        // Assert
        $response->assertNotFound();
    })->with('plan catalogue layers');

    it('is found as a draft by the platform, with its templates', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::plan('DRAFT_PLAN');
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->getJson('/api/v1/plans/DRAFT_PLAN');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonCount((int) DB::table('feature_catalog')->count(), 'data.templates');
    })->with('plan catalogue layers');
});

describe('the feature catalogue', function () {
    it('lists every feature by module with its Bangla description and whether it takes a limit', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $features = $this->getJson('/api/v1/features')->assertOk()->json('data');

        // Assert
        $billing = collect($features)->firstWhere('code', 'module.billing');
        expect(array_column($features, 'module'))->toBe(collect($features)->pluck('module')->sort()->values()->all())
            ->and($billing['description']['bn'])->toBe('মিটার রিডিং, বিল ও আদায়')
            ->and($billing['is_limitable'])->toBeFalse();
    })->with('plan catalogue layers');

    it('is refused to a guest', function () {
        // Arrange: nobody signed in

        // Act
        $response = $this->getJson('/api/v1/features');

        // Assert
        $response->assertUnauthorized();
    });
});
