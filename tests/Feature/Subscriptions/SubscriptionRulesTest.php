<?php

/**
 * A building subscription follows its plan version and its own state machine
 * (owner decision D73-3, design V7.37): enforced transitions, one running
 * subscription per building, building, version and start fixed, a new one
 * only on an offered version and inside its dates.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

function moveSubscription(int $subscriptionId, string $status): void
{
    DB::table('building_subscriptions')->where('id', $subscriptionId)->update(['status' => $status]);
}

describe('a building subscription', function () {
    it('moves along its state machine', function (string $from, string $to) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $from]);

        // Act
        moveSubscription($id, $to);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('status'))->toBe($to);
    })->with([
        ['trial', 'active'], ['trial', 'cancelled'], ['trial', 'expired'],
        ['active', 'past_due'], ['active', 'cancelled'], ['active', 'expired'],
        ['past_due', 'active'], ['past_due', 'grace'], ['past_due', 'cancelled'], ['past_due', 'expired'],
        ['grace', 'active'], ['grace', 'cancelled'], ['grace', 'expired'],
    ]);

    it('never skips a step or comes back once ended', function (string $from, string $to) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $from]);

        // Act & Assert
        expect(fn () => moveSubscription($id, $to))->toThrow(QueryException::class, "Status transition {$from} -> {$to} is not allowed");
    })->with([
        ['trial', 'past_due'], ['trial', 'grace'], ['active', 'grace'], ['active', 'trial'],
        ['cancelled', 'active'], ['cancelled', 'trial'], ['expired', 'active'], ['expired', 'grace'],
    ]);

    it('is the only running one of its building', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => $status]);

        // Act & Assert
        expect(fn () => TestRecords::buildingSubscription(['building_id' => $buildingId]))
            ->toThrow(QueryException::class, 'ux_building_subscriptions_one_running');
    })->with(['trial', 'active', 'past_due', 'grace']);

    it('follows one that has ended', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'status' => $status]);

        // Act
        $id = TestRecords::buildingSubscription(['building_id' => $buildingId]);

        // Assert
        expect(DB::table('building_subscriptions')->where('building_id', $buildingId)->where('is_active', true)->pluck('id')->all())->toBe([$id]);
    })->with(['cancelled', 'expired']);

    it('keeps its building, plan version and start', function (string $column, Closure $value) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'active']);
        $newValue = $value();

        // Act & Assert
        expect(fn () => DB::table('building_subscriptions')->where('id', $id)->update([$column => $newValue]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        'building' => ['building_id', fn () => TestRecords::building()],
        'plan version' => ['plan_version_id', fn () => TestRecords::activePlanVersion()],
        'start' => ['starts_at', fn () => '2026-03-01 00:00:00+06'],
    ]);

    it('changes its period while it runs', function (string $status) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $status, 'current_period_start' => '2026-12-01 00:00:00+06']);

        // Act
        DB::table('building_subscriptions')->where('id', $id)->update(['current_period_end' => '2027-01-01 00:00:00+06']);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('current_period_end'))->toStartWith('2026-12-31 18:00:00');
    })->with(['trial', 'active', 'past_due', 'grace']);

    it('keeps its dates once ended', function (string $status, string $column, mixed $value) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('building_subscriptions')->where('id', $id)->update([$column => $value]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        ['cancelled', 'current_period_end', '2037-01-01 00:00:00+06'],
        ['expired', 'grace_ends_at', '2037-01-01 00:00:00+06'],
        ['cancelled', 'ended_at', '2026-12-31 00:00:00+06'],
        ['expired', 'cancel_at_period_end', true],
    ]);

    it('takes only an offered plan version', function (string $status) {
        // Arrange
        $versionId = TestRecords::activePlanVersion();
        if ($status === 'draft') {
            $versionId = TestRecords::planVersion();
        } else {
            DB::table('plan_versions')->where('id', $versionId)->update(['status' => $status]);
        }

        // Act & Assert
        expect(fn () => TestRecords::buildingSubscription(['plan_version_id' => $versionId]))
            ->toThrow(QueryException::class, "plan_versions {$versionId} is {$status}");
    })->with(['draft', 'retired']);

    it('starts inside the dates of its plan version', function (string $from, ?string $to, string $startsAt) {
        // Arrange
        $versionId = TestRecords::activePlanVersion(null, $from, overrides: ['effective_to' => $to]);

        // Act & Assert
        expect(fn () => TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'starts_at' => $startsAt]))
            ->toThrow(QueryException::class, 'outside the version\'s dates');
    })->with([
        'before the version' => ['2026-06-01', null, '2026-05-31 23:59:00+06'],
        'after the version' => ['2026-01-01', '2026-06-30', '2026-07-01 00:00:00+06'],
    ]);

    it('reads its start on the building\'s calendar', function (string $from, ?string $to, string $startsAt) {
        // Arrange: Dhaka is six hours ahead of UTC
        $versionId = TestRecords::activePlanVersion(null, $from, overrides: ['effective_to' => $to]);

        // Act
        $id = TestRecords::buildingSubscription(['plan_version_id' => $versionId, 'starts_at' => $startsAt]);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('plan_version_id'))->toBe($versionId);
    })->with([
        'first day in Dhaka, day before in UTC' => ['2026-06-01', null, '2026-06-01 00:30:00+06'],
        'last day of the version in Dhaka' => ['2026-01-01', '2026-06-30', '2026-06-30 23:59:00+06'],
    ]);
});
