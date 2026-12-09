<?php

/**
 * The plan catalogue's models (Phase 5D-1): plans keyed by their code,
 * versions with their features and running subscriptions, templates keyed by
 * plan and feature together, and the feature catalogue keyed by its code.
 */

use App\Models\Subscriptions\BuildingSubscription;
use App\Models\Subscriptions\FeatureCatalogEntry;
use App\Models\Subscriptions\PlanFeatureTemplate;
use App\Models\Subscriptions\PlanVersion;
use App\Models\Subscriptions\SaasPlan;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

describe('a plan', function () {
    it('is found in a route by its code', function () {
        // Arrange
        $plan = SaasPlan::query()->where('code', 'BILLING_ONLY')->firstOrFail();

        // Act
        $found = (new SaasPlan)->resolveRouteBinding('BILLING_ONLY');

        // Assert
        expect($found?->is($plan))->toBeTrue();
    });

    it('reads its Bangla name from its translations', function () {
        // Arrange: seeded by the catalogue migration

        // Act
        $plan = SaasPlan::query()->where('code', 'BILLING_ONLY')->firstOrFail();

        // Assert
        expect($plan->translations['bn']['name'])->toBe('শুধু বিলিং');
    });
});

describe('a plan version', function () {
    it('belongs to its plan and holds its features', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion(features: ['module.billing', 'module.gas_supply']);

        // Act
        $version = PlanVersion::query()->with(['plan', 'features'])->findOrFail($versionId);

        // Assert
        expect($version->plan->versions()->pluck('id')->all())->toBe([$versionId])
            ->and($version->features->pluck('feature_code')->sort()->values()->all())->toBe(['module.billing', 'module.gas_supply']);
    });

    it('counts only its running subscriptions', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 14]);
        TestRecords::buildingSubscription(['plan_version_id' => $versionId]);
        TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'status' => 'cancelled']);

        // Act
        $version = PlanVersion::query()
            ->withCount(['subscriptions as running_subscriptions_count' => fn ($query) => $query->running()])
            ->findOrFail($versionId);

        // Assert
        expect($version->running_subscriptions_count)->toBe(1)
            ->and(BuildingSubscription::query()->where('plan_version_id', $versionId)->count())->toBe(2);
    });
});

describe('a plan feature template', function () {
    it('saves only its own row, keyed by plan and feature', function () {
        // Arrange
        $planId = (int) DB::table('saas_plans')->where('code', 'BILLING_ONLY')->value('id');
        $template = PlanFeatureTemplate::query()
            ->where('saas_plan_id', $planId)->where('feature_code', 'module.gas_supply')->firstOrFail();

        // Act
        $template->forceFill(['enabled' => true])->save();

        // Assert
        expect(DB::table('plan_feature_templates')->where('saas_plan_id', $planId)->where('enabled', true)->pluck('feature_code')->sort()->values()->all())
            ->toBe(['module.billing', 'module.gas_supply'])
            ->and(DB::table('plan_feature_templates')->where('feature_code', 'module.gas_supply')->where('enabled', true)->count())
            ->toBe(3);
    });
});

describe('the feature catalogue', function () {
    it('finds a feature by its code', function () {
        // Arrange: seeded by the catalogue migration

        // Act
        $feature = FeatureCatalogEntry::query()->find('module.billing');

        // Assert
        expect($feature?->module_code)->toBe('billing')
            ->and($feature?->is_limitable)->toBeFalse();
    });
});
