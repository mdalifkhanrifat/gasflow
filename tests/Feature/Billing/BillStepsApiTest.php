<?php

/**
 * Approving, issuing, locking, sending back and cancelling the bills of a
 * month, and voiding one (Phase 8B-3, V7.62).
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
});

dataset('step layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** February with two drafted bills in review, and the vendor's admin signed in; gives the cycle. */
function billedFebruary(BillingWorld $world, bool $rowLevelSecurity = true): int
{
    $world->startBilling();
    $periodId = $world->february([[$world->flat('A-1'), 20], [$world->flat('A-2'), 10]]);
    $world->signIn('organization.admin', $world->vendorId, $rowLevelSecurity);

    return test()->postJson("{$world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
}

/** @param  list<string>  $statuses  moved there one after the other, each with a reason */
function moveFebruary(BillingWorld $world, int $cycleId, array $statuses)
{
    foreach ($statuses as $status) {
        $response = test()->putJson("{$world->url}/billing-cycles/{$cycleId}/status", ['status' => $status, 'reason' => 'Checked']);
    }

    return $response;
}

/** @return list<string> */
function billStatuses(): array
{
    return DB::table('invoices')->orderBy('flat_code_snapshot')->orderBy('id')->pluck('status')->all();
}

function billOf(string $flat): string
{
    return DB::table('invoices')->where('flat_code_snapshot', $flat)->orderByDesc('id')->value('public_id');
}

describe('the steps of a month', function () {
    it('take the invoices along', function (array $steps, string $status, bool $rowLevelSecurity) {
        // Arrange
        $cycleId = billedFebruary($this->world, $rowLevelSecurity);

        // Act
        $response = moveFebruary($this->world, $cycleId, $steps);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', end($steps));
        expect(billStatuses())->toBe([$status, $status]);
    })->with([
        'approved' => [['approved'], 'approved'],
        'sent back to review' => [['approved', 'review'], 'approved'],
        'issued' => [['approved', 'issued'], 'issued'],
        'locked' => [['approved', 'issued', 'locked'], 'issued'],
        'cancelled' => [['cancelled'], 'void'],
    ])->with('step layers');

    it('are calculated again first when the rate changed (probe 8C-3, B)', function (bool $rowLevelSecurity) {
        // Arrange
        $cycleId = billedFebruary($this->world, $rowLevelSecurity);
        DB::statement('RESET ROLE');
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');
        if ($rowLevelSecurity) {
            useAppRole();
        }

        // Act
        $response = moveFebruary($this->world, $cycleId, ['approved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.rates_changed')]);
        $this->putJson("{$this->world->url}/billing-cycles/{$cycleId}/calculation")->assertOk();
        moveFebruary($this->world, $cycleId, ['approved'])->assertOk();
    })->with('step layers');

    it('give the bills their day of issue and their due day', function (string $today, string $due) {
        // Arrange
        $cycleId = billedFebruary($this->world);
        moveFebruary($this->world, $cycleId, ['approved']);
        $this->travelTo($today);

        // Act
        moveFebruary($this->world, $cycleId, ['issued'])->assertOk();

        // Assert
        $days = DB::selectOne("select issued_at is not null as issued, (due_at at time zone 'Asia/Dhaka')::text as due from invoices limit 1");
        expect($days)->issued->toBeTrue()->due->toBe($due);
    })->with([
        'before the due day' => ['2026-03-05 10:00:00+06', '2026-03-15 23:59:59'],
        'after the due day' => ['2026-03-20 10:00:00+06', '2026-03-20 23:59:59'],
    ]);

    it('let the month be billed again once it is cancelled', function () {
        // Arrange
        $cycleId = billedFebruary($this->world);
        $periodId = DB::table('billing_cycles')->where('id', $cycleId)->value('reading_period_id');
        moveFebruary($this->world, $cycleId, ['cancelled']);

        // Act
        $response = test()->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.invoices', 2);
    });

    it('are not skipped or taken back', function (array $before, string $status) {
        // Arrange
        $cycleId = billedFebruary($this->world);
        if ($before !== []) {
            moveFebruary($this->world, $cycleId, $before)->assertOk();
        }

        // Act & Assert
        moveFebruary($this->world, $cycleId, [$status])->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.move_refused')]);
    })->with([
        'issued from review' => [[], 'issued'],
        'locked before issue' => [['approved'], 'locked'],
        'back to review after issue' => [['approved', 'issued'], 'review'],
        'cancelled after issue' => [['approved', 'issued'], 'cancelled'],
    ]);

    it('ask for a reason', function (array $before, string $status) {
        // Arrange
        $cycleId = billedFebruary($this->world);
        if ($before !== []) {
            moveFebruary($this->world, $cycleId, $before)->assertOk();
        }

        // Act
        $response = test()->putJson("{$this->world->url}/billing-cycles/{$cycleId}/status", ['status' => $status]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reason' => __('billing.reason_needed')]);
    })->with(['to cancel' => [[], 'cancelled'], 'to send back' => [['approved'], 'review']]);

    it('need a bill that stands', function () {
        // Arrange
        $cycleId = billedFebruary($this->world);
        foreach (['A-1', 'A-2'] as $flat) {
            test()->putJson("{$this->world->url}/invoices/".billOf($flat).'/status', ['status' => 'void', 'reason' => 'Wrong'])->assertOk();
        }

        // Act & Assert
        moveFebruary($this->world, $cycleId, ['approved'])->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.cycle_empty')]);
    });

    it('are the organization admin\'s, not the manager\'s', function () {
        // Arrange
        $cycleId = billedFebruary($this->world);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        moveFebruary($this->world, $cycleId, ['approved'])->assertForbidden();
        expect(billStatuses())->toBe(['draft', 'draft']);
    });

    it('are not found for who only reads the bills', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $cycleId = billedFebruary($this->world);
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        moveFebruary($this->world, $cycleId, ['approved'])->assertNotFound();
    })->with([['organization.vendor_staff', 'vendorId'], ['organization.admin', 'ownerId']])->with('step layers');
});

describe('voiding a bill', function () {
    it('is possible until it is issued', function (array $before, bool $rowLevelSecurity) {
        // Arrange
        $cycleId = billedFebruary($this->world, $rowLevelSecurity);
        if ($before !== []) {
            moveFebruary($this->world, $cycleId, $before)->assertOk();
        }

        // Act
        $response = test()->putJson("{$this->world->url}/invoices/".billOf('A-1').'/status', ['status' => 'void', 'reason' => 'Wrong reading']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'void');
        expect(DB::table('status_change_logs')->where('entity_name', 'invoices')->where('to_status', 'void')->value('reason'))->toBe('Wrong reading');
    })->with(['a draft' => [[]], 'an approved one' => [['approved']]])->with('step layers');

    it('is refused once it is issued', function () {
        // Arrange
        moveFebruary($this->world, billedFebruary($this->world), ['approved', 'issued'])->assertOk();

        // Act
        $response = test()->putJson("{$this->world->url}/invoices/".billOf('A-1').'/status', ['status' => 'void', 'reason' => 'Wrong']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.move_refused')]);
    });

    it('asks for a reason', function () {
        // Arrange
        billedFebruary($this->world);

        // Act & Assert
        test()->putJson("{$this->world->url}/invoices/".billOf('A-1').'/status', ['status' => 'void'])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason' => __('billing.reason_needed')]);
    });

    it('is corrected by sending the month back and calculating again', function () {
        // Arrange
        $cycleId = billedFebruary($this->world);
        moveFebruary($this->world, $cycleId, ['approved'])->assertOk();
        test()->putJson("{$this->world->url}/invoices/".billOf('A-1').'/status', ['status' => 'void', 'reason' => 'Wrong'])->assertOk();
        moveFebruary($this->world, $cycleId, ['review'])->assertOk();

        // Act
        test()->putJson("{$this->world->url}/billing-cycles/{$cycleId}/calculation")->assertOk()->assertJsonPath('meta.drafted', 1);
        moveFebruary($this->world, $cycleId, ['approved', 'issued'])->assertOk();

        // Assert
        expect(billStatuses())->toBe(['void', 'issued', 'issued']);
    });

    it('is not the manager\'s, and not found for the owner', function () {
        // Arrange
        billedFebruary($this->world);
        $url = "{$this->world->url}/invoices/".billOf('A-1').'/status';

        // Act & Assert
        $this->world->signIn('building.manager', $this->world->vendorId);
        test()->putJson($url, ['status' => 'void', 'reason' => 'Wrong'])->assertForbidden();
        $this->world->signIn('organization.admin', $this->world->ownerId);
        test()->putJson($url, ['status' => 'void', 'reason' => 'Wrong'])->assertNotFound();
    });
});

describe('who decides', function () {
    it('is told with the cycles', function (string $role, bool $decides) {
        // Arrange
        billedFebruary($this->world);
        $this->world->signIn($role, $this->world->vendorId);

        // Act & Assert
        test()->getJson("{$this->world->url}/billing-cycles")->assertOk()->assertJsonPath('meta.decides', $decides);
    })->with([['organization.admin', true], ['building.manager', false]]);
});
