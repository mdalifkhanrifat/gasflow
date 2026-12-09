<?php

/**
 * Who reads the plan catalogue (owner decision D75-7, design V7.40): offered
 * and retired plans and versions, with their features, are read by any
 * signed-in user; drafts and the default feature templates only with
 * platform.catalogue.manage; nothing without a user context.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/**
 * A plan with a draft, an offered and a retired version (each with
 * module.billing) and a default feature, written by the test login.
 *
 * @return array{plan: int, draft: int, offered: int, retired: int}
 */
function planCatalogue(): array
{
    $planId = (int) DB::table('saas_plans')->insertGetId(['code' => 'PLAN_'.strtoupper(Str::random(8)), 'name' => 'Plan', 'status' => 'active']);
    DB::table('plan_feature_templates')->insert(['saas_plan_id' => $planId, 'feature_code' => 'module.billing']);
    $retired = TestRecords::activePlanVersion($planId, '2026-01-01', overrides: ['effective_to' => '2026-06-30']);
    DB::table('plan_versions')->where('id', $retired)->update(['status' => 'retired']);
    $offered = TestRecords::activePlanVersion($planId, '2026-07-01', overrides: ['effective_to' => '2026-12-31']);
    $draft = TestRecords::planVersion($planId, '2027-01-01');
    DB::table('plan_features')->insert(['plan_version_id' => $draft, 'feature_code' => 'module.billing']);

    return ['plan' => $planId, 'draft' => $draft, 'offered' => $offered, 'retired' => $retired];
}

/**
 * What the runtime role sees of the plan.
 *
 * @param  array{plan: int, draft: int, offered: int, retired: int}  $catalogue
 * @return array{plans: int, versions: list<int>, features: list<int>, templates: int}
 */
function seenOfPlan(array $catalogue): array
{
    $versions = DB::table('plan_versions')->where('saas_plan_id', $catalogue['plan'])->orderBy('id')->pluck('id')->all();

    return [
        'plans' => DB::table('saas_plans')->where('id', $catalogue['plan'])->count(),
        'versions' => $versions,
        'features' => DB::table('plan_features')->whereIn('plan_version_id', [$catalogue['draft'], $catalogue['offered'], $catalogue['retired']])
            ->orderBy('plan_version_id')->pluck('plan_version_id')->all(),
        'templates' => DB::table('plan_feature_templates')->where('saas_plan_id', $catalogue['plan'])->count(),
    ];
}

describe('the plan catalogue', function () {
    it('shows a signed-in member what is offered and was sold, without drafts or templates', function () {
        // Arrange
        $catalogue = planCatalogue();
        $organizationId = TestRecords::organization();
        $userId = TestRecords::user();
        TestRecords::membership($organizationId, $userId);
        useAppRole();
        setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);

        // Act
        $seen = seenOfPlan($catalogue);

        // Assert
        expect($seen)->toBe([
            'plans' => 1,
            'versions' => [$catalogue['retired'], $catalogue['offered']],
            'features' => [$catalogue['retired'], $catalogue['offered']],
            'templates' => 0,
        ]);
    });

    it('hides a draft plan from a signed-in member', function () {
        // Arrange
        $planId = (int) DB::table('saas_plans')->insertGetId(['code' => 'PLAN_DRAFT', 'name' => 'Draft plan', 'status' => 'draft']);
        $userId = TestRecords::user();
        useAppRole();
        setDatabaseContext(['user_id' => $userId, 'organization_id' => '']);

        // Act
        $seen = DB::table('saas_plans')->where('id', $planId)->count();

        // Assert
        expect($seen)->toBe(0);
    });

    it('shows nothing without a user context', function () {
        // Arrange
        $catalogue = planCatalogue();
        useAppRole();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);

        // Act
        $seen = seenOfPlan($catalogue);

        // Assert
        expect($seen)->toBe(['plans' => 0, 'versions' => [], 'features' => [], 'templates' => 0]);
    });

    it('shows the platform everything, drafts and templates too', function () {
        // Arrange
        $catalogue = planCatalogue();
        useAppRole();
        setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);

        // Act
        $seen = seenOfPlan($catalogue);

        // Assert
        expect($seen)->toBe([
            'plans' => 1,
            'versions' => [$catalogue['retired'], $catalogue['offered'], $catalogue['draft']],
            'features' => [$catalogue['retired'], $catalogue['offered'], $catalogue['draft']],
            'templates' => 1,
        ]);
    });
});
