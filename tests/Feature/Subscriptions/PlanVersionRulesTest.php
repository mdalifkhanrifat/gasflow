<?php

/**
 * What a plan version sells is fixed once it is offered (owner decision
 * D73-2, design V7.36): plans and versions go draft -> active -> retired,
 * a version's terms and features are frozen after draft, an offered version
 * has an enabled feature, and a limit belongs to a limitable feature.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

function newSaasPlan(string $status = 'active'): int
{
    return (int) DB::table('saas_plans')->insertGetId(['code' => 'PLAN_'.strtoupper(Str::random(8)), 'name' => 'Plan', 'status' => $status]);
}

function moveSaasPlan(int $planId, string $status): void
{
    DB::table('saas_plans')->where('id', $planId)->update(['status' => $status]);
}

function movePlanVersion(int $versionId, string $status): void
{
    DB::table('plan_versions')->where('id', $versionId)->update(['status' => $status]);
}

describe('a plan', function () {
    it('is offered after its draft', function () {
        // Arrange
        $planId = newSaasPlan('draft');

        // Act
        moveSaasPlan($planId, 'active');

        // Assert
        expect(DB::table('saas_plans')->where('id', $planId)->value('status'))->toBe('active');
    });

    it('never goes back', function (string $from, string $to) {
        // Arrange
        $planId = newSaasPlan();
        if ($from === 'retired') {
            moveSaasPlan($planId, 'retired');
        }

        // Act & Assert
        expect(fn () => moveSaasPlan($planId, $to))->toThrow(QueryException::class, 'not allowed');
    })->with([
        'active to draft' => ['active', 'draft'],
        'retired to active' => ['retired', 'active'],
    ]);

    it('retires only once none of its versions is offered', function () {
        // Arrange
        $planId = newSaasPlan();
        TestRecords::activePlanVersion($planId);

        // Act & Assert
        expect(fn () => moveSaasPlan($planId, 'retired'))->toThrow(QueryException::class, 'cannot become retired');
    });

    it('retires with its versions retired or still drafts', function () {
        // Arrange
        $planId = newSaasPlan();
        $versionId = TestRecords::activePlanVersion($planId, '2026-01-01', overrides: ['effective_to' => '2026-06-30']);
        movePlanVersion($versionId, 'retired');
        TestRecords::planVersion($planId, '2026-07-01');

        // Act
        moveSaasPlan($planId, 'retired');

        // Assert
        expect(DB::table('saas_plans')->where('id', $planId)->value('status'))->toBe('retired');
    });

    it('gets no new version once retired', function () {
        // Arrange
        $planId = newSaasPlan();
        moveSaasPlan($planId, 'retired');

        // Act & Assert
        expect(fn () => TestRecords::planVersion($planId))->toThrow(QueryException::class, 'can no longer change');
    });

    it('offers a version only while it is offered itself', function () {
        // Arrange
        $planId = newSaasPlan('draft');

        // Act & Assert
        expect(fn () => TestRecords::activePlanVersion($planId))->toThrow(QueryException::class, 'needs it to be active');
    });
});

describe('a plan version', function () {
    it('is offered with an enabled feature', function () {
        // Act
        $versionId = TestRecords::activePlanVersion();

        // Assert
        expect(DB::table('plan_versions')->where('id', $versionId)->value('status'))->toBe('active');
    });

    it('is not offered without an enabled feature', function (bool $withDisabledFeature) {
        // Arrange
        $versionId = TestRecords::planVersion();
        if ($withDisabledFeature) {
            DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'module.billing', 'enabled' => false]);
        }

        // Act & Assert
        expect(fn () => movePlanVersion($versionId, 'active'))
            ->toThrow(QueryException::class, "plan_versions {$versionId} cannot become active: it has no plan_features with enabled");
    })->with(['no feature' => false, 'a disabled feature' => true]);

    it('keeps its terms once offered', function (string $column, mixed $value) {
        // Arrange
        $versionId = TestRecords::activePlanVersion();

        // Act & Assert
        expect(fn () => DB::table('plan_versions')->where('id', $versionId)->update([$column => $value]))
            ->toThrow(QueryException::class, 'can no longer change');
    })->with([
        'price' => ['price', 1],
        'currency' => ['currency', 'USD'],
        'interval' => ['billing_interval', 'yearly'],
        'start' => ['effective_from', '2025-01-01'],
        'trial days' => ['trial_days', 90],
        'number' => ['version_no', 99],
        'plan' => ['saas_plan_id', fn () => newSaasPlan()],
    ]);

    it('changes its terms while a draft', function () {
        // Arrange
        $versionId = TestRecords::planVersion();

        // Act
        DB::table('plan_versions')->where('id', $versionId)->update(['price' => 2500, 'trial_days' => 14]);

        // Assert
        expect((float) DB::table('plan_versions')->where('id', $versionId)->value('price'))->toBe(2500.0);
    });

    it('gets an end while offered, so the next version can follow', function () {
        // Arrange
        $planId = newSaasPlan();
        $versionId = TestRecords::activePlanVersion($planId);

        // Act
        DB::table('plan_versions')->where('id', $versionId)->update(['effective_to' => '2026-06-30']);
        $nextId = TestRecords::planVersion($planId, '2026-07-01', ['price' => 2000]);

        // Assert
        expect(DB::table('plan_versions')->where('id', $nextId)->value('status'))->toBe('draft');
    });

    it('keeps its end once retired', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion(overrides: ['effective_to' => '2026-06-30']);
        movePlanVersion($versionId, 'retired');

        // Act & Assert
        expect(fn () => DB::table('plan_versions')->where('id', $versionId)->update(['effective_to' => '2027-06-30']))
            ->toThrow(QueryException::class, 'can no longer change');
    });

    it('never goes back', function (string $to) {
        // Arrange
        $versionId = TestRecords::activePlanVersion();
        movePlanVersion($versionId, 'retired');

        // Act & Assert
        expect(fn () => movePlanVersion($versionId, $to))->toThrow(QueryException::class, 'not allowed');
    })->with(['active', 'draft']);

    it('leaves the dates of a hidden draft free for another version', function () {
        // Arrange
        $planId = newSaasPlan();
        $draftId = TestRecords::planVersion($planId);
        DB::table('plan_versions')->where('id', $draftId)->delete();

        // Act
        $versionId = TestRecords::planVersion($planId);

        // Assert
        expect(DB::table('plan_versions')->where('id', $versionId)->exists())->toBeTrue();
    });
});

describe('the features of a plan version', function () {
    it('get no new feature once the version is offered or retired', function (string $status) {
        // Arrange
        $versionId = TestRecords::activePlanVersion(overrides: ['effective_to' => '2026-06-30']);
        if ($status === 'retired') {
            movePlanVersion($versionId, 'retired');
        }

        // Act & Assert
        expect(fn () => DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'module.gas_supply']))
            ->toThrow(QueryException::class, 'can no longer change');
    })->with(['active', 'retired']);

    it('do not change once the version is offered', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion();

        // Act & Assert
        expect(fn () => DB::table('plan_features')->where('plan_version_id', $versionId)->update(['enabled' => false]))
            ->toThrow(QueryException::class, 'can no longer change');
    });

    it('take a limit only on a limitable feature', function () {
        // Arrange
        $versionId = TestRecords::planVersion();

        // Act & Assert
        expect(fn () => DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'module.billing', 'limit_value' => 5]))
            ->toThrow(QueryException::class, 'Feature module.billing has no limit');
    });

    it('take a limit on a limitable feature', function () {
        // Arrange
        DB::table('feature_catalog')->insert(['feature_code' => 'limits.flats', 'module_code' => 'buildings', 'description' => 'Flats per building', 'is_limitable' => true]);
        $versionId = TestRecords::planVersion();

        // Act
        DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'limits.flats', 'limit_value' => 120]);

        // Assert
        expect(DB::table('plan_features')->where('plan_version_id', $versionId)->value('limit_value'))->toBe(120);
    });

    it('never take a negative limit', function () {
        // Arrange
        DB::table('feature_catalog')->insert(['feature_code' => 'limits.flats', 'module_code' => 'buildings', 'description' => 'Flats per building', 'is_limitable' => true]);
        $versionId = TestRecords::planVersion();

        // Act & Assert
        expect(fn () => DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => 'limits.flats', 'limit_value' => -1]))
            ->toThrow(QueryException::class, 'ck_plan_features_limit_value');
    });
});

describe('the number and end of a plan version', function () {
    it('number a new version above its plan\'s latest', function (int $number) {
        // Arrange: version 5 of a plan
        $planId = (int) DB::table('plan_versions')->where('id', TestRecords::planVersion(null, '2026-01-01', ['version_no' => 5, 'effective_to' => '2026-06-30']))->value('saas_plan_id');

        // Act & Assert
        expect(fn () => TestRecords::planVersion($planId, '2026-07-01', ['version_no' => $number]))
            ->toThrow(QueryException::class, "is numbered {$number}, not above its latest version 5");
    })->with([3, 5]);

    it('let a yearly version share the number of a monthly one', function () {
        // Arrange: monthly version 1
        $planId = (int) DB::table('plan_versions')->where('id', TestRecords::planVersion(null, '2026-01-01', ['version_no' => 1]))->value('saas_plan_id');

        // Act
        $yearly = TestRecords::planVersion($planId, '2026-01-01', ['version_no' => 1, 'billing_interval' => 'yearly']);

        // Assert
        expect(DB::table('plan_versions')->where('id', $yearly)->value('version_no'))->toBe(1);
    });

    it('keep its number even as a draft', function () {
        // Arrange
        $versionId = TestRecords::planVersion();

        // Act & Assert
        expect(fn () => DB::table('plan_versions')->where('id', $versionId)->update(['version_no' => 9]))
            ->toThrow(QueryException::class, 'version_no can no longer change');
    });

    it('never end before one of its subscribers starts', function () {
        // Arrange: a subscriber from 1 June (Dhaka)
        $versionId = TestRecords::activePlanVersion(null, '2026-01-01');
        TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'status' => 'active', 'starts_at' => '2026-06-01 00:00:00+06']);

        // Act & Assert
        expect(fn () => DB::table('plan_versions')->where('id', $versionId)->update(['effective_to' => '2026-05-31']))
            ->toThrow(QueryException::class, 'cannot end on 2026-05-31: a subscription to it starts on 2026-06-01');
    });

    it('end on the day its last subscriber starts', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion(null, '2026-01-01');
        TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'status' => 'active', 'starts_at' => '2026-06-01 00:00:00+06']);

        // Act
        DB::table('plan_versions')->where('id', $versionId)->update(['effective_to' => '2026-06-01']);

        // Assert
        expect(DB::table('plan_versions')->where('id', $versionId)->value('effective_to'))->toBe('2026-06-01');
    });

    it('retire with running subscribers, who keep their price', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion();
        $subscriptionId = TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'status' => 'active']);

        // Act
        movePlanVersion($versionId, 'retired');

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $subscriptionId)->value('is_active'))->toBeTrue();
    });
});

describe('the default features of a plan', function () {
    it('change while the plan is offered', function () {
        // Arrange
        $planId = newSaasPlan('active');
        DB::table('plan_feature_templates')->insert(['saas_plan_id' => $planId, 'feature_code' => 'module.billing']);

        // Act
        DB::table('plan_feature_templates')->where('saas_plan_id', $planId)->update(['enabled' => false]);

        // Assert
        expect(DB::table('plan_feature_templates')->where('saas_plan_id', $planId)->value('enabled'))->toBeFalse();
    });

    it('stay as they were once the plan is retired', function (Closure $change) {
        // Arrange
        $planId = newSaasPlan('active');
        DB::table('plan_feature_templates')->insert(['saas_plan_id' => $planId, 'feature_code' => 'module.billing']);
        moveSaasPlan($planId, 'retired');

        // Act & Assert
        expect(fn () => $change($planId))->toThrow(QueryException::class, 'saas_plans');
    })->with([
        'switched off' => [fn (int $planId) => DB::table('plan_feature_templates')->where('saas_plan_id', $planId)->update(['enabled' => false])],
        'one added' => [fn (int $planId) => DB::table('plan_feature_templates')->insert(['saas_plan_id' => $planId, 'feature_code' => 'module.gas_supply'])],
    ]);
});
