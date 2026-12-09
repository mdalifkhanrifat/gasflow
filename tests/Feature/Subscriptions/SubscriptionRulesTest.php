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

/**
 * Moves a subscription to the status with the dates that status needs
 * (V7.40): a first period when a trial becomes active, a grace end in grace,
 * none after it.
 */
function moveSubscription(int $subscriptionId, string $status): void
{
    $row = DB::table('building_subscriptions')->where('id', $subscriptionId)->first();
    $dates = match (true) {
        $status === 'active' && $row->current_period_start === null => [
            'current_period_start' => $row->starts_at,
            'current_period_end' => TestRecords::onBuildingCalendar($row->building_id, $row->starts_at, '1 month'),
        ],
        $status === 'grace' => ['grace_ends_at' => now()->addDays(7)],
        $row->status === 'grace' && $status === 'active' => ['grace_ends_at' => null],
        default => [],
    };
    DB::table('building_subscriptions')->where('id', $subscriptionId)->update(['status' => $status, ...$dates]);
}

/**
 * A subscription row straight in the table (no helper defaults), on a new
 * building and a new offered monthly version with the given trial days.
 *
 * @param  array<string, mixed>  $row
 */
function rawSubscription(array $row, int $trialDays = 14, string $interval = 'monthly'): int
{
    return (int) DB::table('building_subscriptions')->insertGetId([
        'building_id' => TestRecords::building(),
        'plan_version_id' => TestRecords::activePlanVersion(overrides: ['trial_days' => $trialDays, 'billing_interval' => $interval]),
        'starts_at' => '2026-12-01 00:00:00+06',
        ...$row,
    ]);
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

    it('moves on to its next period while it runs', function (string $status) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $status, 'starts_at' => '2026-12-01 00:00:00+06']);

        // Act
        DB::table('building_subscriptions')->where('id', $id)
            ->update(['current_period_start' => '2027-01-01 00:00:00+06', 'current_period_end' => '2027-02-01 00:00:00+06']);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('current_period_end'))->toStartWith('2027-01-31 18:00:00');
    })->with(['active', 'past_due', 'grace']);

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

describe('the dates of a building subscription', function () {
    it('give a trial its end', function (array $row) {
        // Arrange: a trial with no end, or one ending before it starts

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'trial', ...$row]))
            ->toThrow(QueryException::class, 'ck_building_subscriptions_dates_match_status');
    })->with([
        'no end' => [[]],
        'end before the start' => [['trial_ends_at' => '2026-11-30 00:00:00+06']],
    ]);

    it('allow a trial only on a version with trial days', function () {
        // Arrange: a version without trial days

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'trial', 'trial_ends_at' => '2026-12-05 00:00:00+06'], trialDays: 0))
            ->toThrow(QueryException::class, 'has no trial days');
    });

    it('end a trial within the version\'s trial days', function () {
        // Arrange: 14 trial days from 1 December end on 15 December

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'trial', 'trial_ends_at' => '2026-12-15 00:00:01+06']))
            ->toThrow(QueryException::class, 'The trial ends after the 14 trial days');
    });

    it('take a trial of the full trial days', function () {
        // Arrange: the last moment of the 14 days

        // Act
        $id = rawSubscription(['status' => 'trial', 'trial_ends_at' => '2026-12-15 00:00:00+06']);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('status'))->toBe('trial');
    });

    it('give a running subscription its current period', function () {
        // Arrange: active with no period

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'active']))
            ->toThrow(QueryException::class, 'ck_building_subscriptions_dates_match_status');
    });

    it('make a period last exactly the plan\'s interval', function (string $interval, string $end) {
        // Arrange: a period from 1 December on the building's calendar

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'active', 'current_period_start' => '2026-12-01 00:00:00+06', 'current_period_end' => $end], interval: $interval))
            ->toThrow(QueryException::class, "A {$interval} period of");
    })->with([
        'monthly, 400 days' => ['monthly', '2028-01-05 00:00:00+06'],
        'monthly, ten years' => ['monthly', '2036-12-01 00:00:00+06'],
        'yearly, one month' => ['yearly', '2027-01-01 00:00:00+06'],
    ]);

    it('take a period of one interval on the building\'s calendar', function (string $interval, string $end) {
        // Arrange: a period from 1 December, Dhaka time

        // Act
        $id = rawSubscription(['status' => 'active', 'current_period_start' => '2026-12-01 00:00:00+06', 'current_period_end' => $end], interval: $interval);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $id)->value('status'))->toBe('active');
    })->with([
        'monthly' => ['monthly', '2027-01-01 00:00:00+06'],
        'yearly' => ['yearly', '2027-12-01 00:00:00+06'],
    ]);

    it('refuse a period that starts before the subscription', function () {
        // Arrange: a period from 1 November for a subscription from 1 December

        // Act & Assert
        expect(fn () => rawSubscription(['status' => 'active', 'current_period_start' => '2026-11-01 00:00:00+06', 'current_period_end' => '2026-12-01 00:00:00+06']))
            ->toThrow(QueryException::class, 'The current period starts before the subscription');
    });

    it('keep a grace end to grace', function (string $status, array $change) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $status]);

        // Act & Assert
        expect(fn () => DB::table('building_subscriptions')->where('id', $id)->update($change))
            ->toThrow(QueryException::class, 'ck_building_subscriptions_dates_match_status');
    })->with([
        'grace end while active' => ['active', ['grace_ends_at' => '2027-01-08 00:00:00+06']],
        'grace without its end' => ['past_due', ['status' => 'grace']],
        'back to active keeping the grace end' => ['grace', ['status' => 'active']],
    ]);

    it('refuse an end time while it runs', function (string $column) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'active']);

        // Act & Assert
        expect(fn () => DB::table('building_subscriptions')->where('id', $id)->update([$column => now()]))
            ->toThrow(QueryException::class, 'ck_building_subscriptions_dates_match_status');
    })->with(['cancelled_at', 'ended_at']);

    it('are stamped when it ends', function (string $from, string $status, bool $cancelled) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $from]);

        // Act
        DB::table('building_subscriptions')->where('id', $id)->update(['status' => $status]);

        // Assert
        $row = DB::table('building_subscriptions')->where('id', $id)->first();
        expect($row->ended_at)->not->toBeNull()
            ->and($row->cancelled_at !== null)->toBe($cancelled);
    })->with([
        'trial cancelled' => ['trial', 'cancelled', true],
        'active cancelled' => ['active', 'cancelled', true],
        'trial expired' => ['trial', 'expired', false],
        'grace expired' => ['grace', 'expired', false],
    ]);
});

describe('a new subscription', function () {
    it('is only for a building of an active organization', function (string $status) {
        // Arrange
        $buildingId = TestRecords::building(TestRecords::organization(['status' => $status]));

        // Act & Assert
        expect(fn () => TestRecords::buildingSubscription(['building_id' => $buildingId]))
            ->toThrow(QueryException::class, "is {$status}: its buildings take no new subscription");
    })->with(['pending', 'suspended', 'closed']);

    it('leaves a running one alone when the organization is suspended', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId), 'status' => 'active']);

        // Act
        DB::table('organizations')->where('id', $organizationId)->update(['status' => 'suspended']);

        // Assert
        expect(DB::table('building_subscriptions')->where('id', $subscriptionId)->value('is_active'))->toBeTrue();
    });
});
