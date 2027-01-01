<?php

/**
 * Settling what a back-dated rate changes on issued bills (Phase 8C-3b,
 * V7.65): February is issued at 30, then the rate is 36 from the 15th.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
});

dataset('difference layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** Calculates the month's bills as the admin, moves them through the steps and gives the cycle's path. */
function billMonth(BillingWorld $world, int $periodId, array $steps = ['approved', 'issued'], bool $rowLevelSecurity = true): string
{
    $world->signIn('organization.admin', $world->vendorId, $rowLevelSecurity);
    $cycle = "{$world->url}/billing-cycles/".test()->postJson("{$world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    foreach ($steps as $step) {
        test()->putJson("{$cycle}/status", ['status' => $step])->assertOk();
    }

    return $cycle;
}

/** February of one flat (280 m3, 8400) issued, then another rate from the 15th; the admin is signed in. */
function repricedFebruary(BillingWorld $world, float $rate = 36, ?string $until = null, bool $rowLevelSecurity = true): array
{
    $flat = $world->flat('A-1', until: $until, closing: 280);
    billMonth($world, $world->february([[$flat, 280]]));
    DB::statement('RESET ROLE');
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
    TestRecords::backDatedRate($world->assignmentId, $rate, '2026-02-15', 'GAS');
    $world->signIn('organization.admin', $world->vendorId, $rowLevelSecurity);

    return $flat;
}

function listed(BillingWorld $world): TestResponse
{
    return test()->getJson("{$world->url}/price-differences")->assertOk();
}

/** Decides about everything that is open. */
function decide(BillingWorld $world, string $decision = 'apply', ?string $reason = null): TestResponse
{
    $open = array_values(array_filter(listed($world)->json('data'), fn (array $row): bool => $row['status'] === 'open'));

    return test()->putJson("{$world->url}/price-differences", ['decision' => $decision, 'reason' => $reason,
        'differences' => array_map(fn (array $row): array => ['line_id' => $row['line_id'], 'amount' => $row['amount']], $open)]);
}

describe('the list of differences', function () {
    it('names the bill, the amounts and what would happen', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->charge('OFFICE', 'percentage', 10);
        repricedFebruary($this->world, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = listed($this->world);

        // Assert
        $response->assertJsonCount(1, 'data')->assertJsonPath('meta.decides', true)
            ->assertJsonPath('data.0.id', null)->assertJsonPath('data.0.status', 'open')->assertJsonPath('data.0.outcome', 'next_bill')
            ->assertJsonPath('data.0.invoice.customer', 'Occupant of A-1')->assertJsonPath('data.0.invoice.flat', 'A-1')
            ->assertJsonPath('data.0.billed', '8400.00')->assertJsonPath('data.0.recalculated', '9240.00')
            ->assertJsonPath('data.0.charges', '84.00')->assertJsonPath('data.0.amount', '924.00')
            ->assertJsonPath('data.0.billed_rate', '30.000000')->assertJsonPath('data.0.new_rate', '36.000000');
    })->with('difference layers');

    it('says what settling would do', function (float $rate, ?string $until, string $outcome) {
        // Arrange
        repricedFebruary($this->world, $rate, $until);

        // Act
        $response = listed($this->world);

        // Assert
        $response->assertJsonPath('data.0.outcome', $outcome);
    })->with([
        'more of who stays' => [36, null, 'next_bill'],
        'more of who left' => [36, '2026-02-28', 'tenant_left'],
        'less' => [24, null, 'credit'],
        'less of who left' => [24, '2026-02-28', 'credit'],
    ]);

    it('is read by the vendor and the owner, not by another vendor', function (string $role, string $organization, int $rows, bool $decides) {
        // Arrange
        repricedFebruary($this->world);
        DB::statement('RESET ROLE');
        $organizationId = match ($organization) {
            'owner' => $this->world->ownerId, 'vendor' => $this->world->vendorId,
            default => TestRecords::organization(),
        };
        if ($organization === 'other vendor') {
            setDatabaseContext(['user_id' => '', 'organization_id' => '']);
            TestRecords::accessGrant($this->world->buildingId, $organizationId, ['access_role' => 'gas_vendor']);
            TestRecords::vendorAssignment($this->world->buildingId, '2025-01-01', ['vendor_organization_id' => $organizationId, 'valid_to' => '2025-12-31', 'status' => 'ended']);
        }
        $this->world->signIn($role, $organizationId, false);

        // Act
        $response = listed($this->world);

        // Assert
        $response->assertJsonCount($rows, 'data')->assertJsonPath('meta.decides', $decides);
    })->with([
        'vendor staff' => ['organization.vendor_staff', 'vendor', 1, false],
        'the manager' => ['building.manager', 'vendor', 1, false],
        'the owner' => ['organization.admin', 'owner', 1, false],
        'another vendor' => ['organization.admin', 'other vendor', 0, true],
    ]);
});

describe('applying', function () {
    it('puts more on the customer\'s next bill', function (bool $rowLevelSecurity) {
        // Arrange
        $flat = repricedFebruary($this->world, rowLevelSecurity: $rowLevelSecurity);
        decide($this->world)->assertOk()->assertExactJson(['data' => ['next_bill' => 1, 'credited' => 0, 'waived' => 0, 'left' => 0]]);
        listed($this->world)->assertJsonPath('data.0.status', 'pending');

        // Act
        billMonth($this->world, $this->world->month(3, [[$flat, 300, 280]]), rowLevelSecurity: $rowLevelSecurity);

        // Assert
        $bill = $this->getJson("{$this->world->url}/invoices")->assertOk()->json('data.0.id');
        $response = $this->getJson("{$this->world->url}/invoices/{$bill}")->assertOk();
        $response->assertJsonPath('data.total', '1560.00')->assertJsonPath('data.lines.1.type', 'retro_adjustment')
            ->assertJsonPath('data.lines.1.total', '840.00')->assertJsonPath('data.lines.1.corrects.starts_on', '2026-02-01')
            ->assertJsonPath('data.lines.1.corrects.ends_on', '2026-02-28');
        listed($this->world)->assertJsonCount(0, 'data');
        expect(DB::table('tariff_retro_adjustments')->value('status'))->toBe('applied');
    })->with('difference layers');

    it('credits less on the bill itself', function (bool $rowLevelSecurity) {
        // Arrange
        repricedFebruary($this->world, 24, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = decide($this->world);

        // Assert
        $response->assertOk()->assertJsonPath('data.credited', 1);
        $this->getJson("{$this->world->url}/credit-notes")->assertJsonPath('data.0.amount', '840.00')->assertJsonPath('data.0.status', 'approved')
            ->assertJsonPath('data.0.reason', __('billing.rate_lowered'));
        listed($this->world)->assertJsonCount(0, 'data');
    })->with('difference layers');

    it('waives more of a customer who left', function () {
        // Arrange
        repricedFebruary($this->world, until: '2026-02-28');

        // Act
        $response = decide($this->world);

        // Assert
        $response->assertOk()->assertJsonPath('data.waived', 1);
        listed($this->world)->assertJsonCount(0, 'data');
        expect(DB::table('tariff_retro_adjustments')->value('status'))->toBe('waived');
    });

    it('leaves what is more than is still due', function () {
        // Arrange
        repricedFebruary($this->world, 24);
        $invoice = $this->getJson("{$this->world->url}/invoices")->json('data.0.id');
        $note = $this->postJson("{$this->world->url}/invoices/{$invoice}/credit-notes", ['amount' => '8000', 'reason' => 'Agreed'])->json('data.id');
        $this->putJson("{$this->world->url}/credit-notes/{$note}/status", ['status' => 'approved'])->assertOk();
        listed($this->world)->assertJsonPath('data.0.outcome', 'above_due');

        // Act
        $response = decide($this->world);

        // Assert
        $response->assertOk()->assertJsonPath('data.left', 1);
        listed($this->world)->assertJsonCount(1, 'data');
    });

    it('is refused when the amount is not the one seen', function () {
        // Arrange
        repricedFebruary($this->world);
        $line = listed($this->world)->json('data.0.line_id');

        // Act
        $response = $this->putJson("{$this->world->url}/price-differences", ['decision' => 'apply', 'differences' => [['line_id' => $line, 'amount' => '1.00']]]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['differences' => __('billing.differences_changed')]);
    });

    it('is the admin\'s', function (string $role, string $organization) {
        // Arrange
        repricedFebruary($this->world);
        $line = listed($this->world)->json('data.0');
        $this->world->signIn($role, $organization === 'owner' ? $this->world->ownerId : $this->world->vendorId);

        // Act
        $response = $this->putJson("{$this->world->url}/price-differences", ['decision' => 'apply', 'differences' => [['line_id' => $line['line_id'], 'amount' => $line['amount']]]]);

        // Assert
        expect($response->status())->toBeIn([403, 404])->and(DB::table('tariff_retro_adjustments')->count())->toBe(0);
    })->with(['not the manager\'s' => ['building.manager', 'vendor'], 'not the staff\'s' => ['organization.vendor_staff', 'vendor'], 'not the owner\'s' => ['organization.admin', 'owner']]);
});

describe('waiving', function () {
    it('forgoes an open one with a reason', function () {
        // Arrange
        repricedFebruary($this->world);

        // Act
        $response = decide($this->world, 'waive', 'Agreed with the tenants');

        // Assert
        $response->assertOk()->assertJsonPath('data.waived', 1);
        listed($this->world)->assertJsonCount(0, 'data');
    });

    it('needs the reason', function () {
        // Arrange
        repricedFebruary($this->world);

        // Act
        $response = decide($this->world, 'waive');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('forgoes one that waits for the next bill', function (bool $rowLevelSecurity) {
        // Arrange
        repricedFebruary($this->world, rowLevelSecurity: $rowLevelSecurity);
        decide($this->world)->assertOk();
        $id = listed($this->world)->json('data.0.id');

        // Act
        $response = $this->putJson("{$this->world->url}/price-differences/{$id}/status", ['status' => 'waived', 'reason' => 'Agreed']);

        // Assert
        $response->assertNoContent();
        listed($this->world)->assertJsonCount(0, 'data');
    })->with('difference layers');
});

describe('the bill that takes a difference', function () {
    beforeEach(function () {
        $this->flat = repricedFebruary($this->world);
        decide($this->world)->assertOk();
    });

    it('shows it in the preview', function () {
        // Arrange
        $periodId = $this->world->month(3, [[$this->flat, 300, 280]]);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview");

        // Assert
        $response->assertOk()->assertJsonPath('data.total', '1560.00')->assertJsonPath('data.bills.0.lines.1.corrects.invoice_no', DB::table('invoices')->value('invoice_no'));
    });

    it('is made for it alone when no gas was used', function () {
        // Arrange
        $periodId = $this->world->month(3, [[$this->flat, 280, 280]]);

        // Act
        billMonth($this->world, $periodId);

        // Assert
        expect(DB::table('invoices')->orderByDesc('id')->value('total'))->toBe('840.00');
    });

    it('keeps it when calculated again (probe D10)', function () {
        // Arrange
        $cycle = billMonth($this->world, $this->world->month(3, [[$this->flat, 300, 280]]), []);

        // Act
        $response = $this->putJson("{$cycle}/calculation");

        // Assert
        $response->assertOk();
        expect(DB::table('invoices')->where('status', 'draft')->pluck('total')->all())->toBe(['1560.00']);
    });

    it('is calculated again first when the difference was waived since', function () {
        // Arrange
        $cycle = billMonth($this->world, $this->world->month(3, [[$this->flat, 300, 280]]), []);
        $id = listed($this->world)->json('data.0.id');
        $this->putJson("{$this->world->url}/price-differences/{$id}/status", ['status' => 'waived', 'reason' => 'Agreed'])->assertNoContent();

        // Act
        $response = $this->putJson("{$cycle}/status", ['status' => 'approved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.differences_changed_since')]);
        $this->putJson("{$cycle}/calculation")->assertOk();
        $this->putJson("{$cycle}/status", ['status' => 'approved'])->assertOk();
    });

    it('holds it once approved, and gives it back when void', function () {
        // Arrange
        $cycle = billMonth($this->world, $this->world->month(3, [[$this->flat, 300, 280]]), ['approved']);
        $id = listed($this->world)->json('data.0.id');
        $this->putJson("{$this->world->url}/price-differences/{$id}/status", ['status' => 'waived', 'reason' => 'Agreed'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.difference_on_bill')]);

        // Act
        $bill = $this->getJson("{$cycle}/invoices")->json('data.0.id');
        $response = $this->putJson("{$this->world->url}/invoices/{$bill}/status", ['status' => 'void', 'reason' => 'Wrong month']);

        // Assert
        $response->assertOk();
        listed($this->world)->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.0.on_invoice', null);
    });
});

it('waits for no next bill of a vendor that has left', function () {
    // Arrange
    repricedFebruary($this->world);
    DB::statement('RESET ROLE');
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
    DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-28', 'status' => 'ended']);

    // Act
    $response = listed($this->world);

    // Assert
    $response->assertJsonPath('data.0.outcome', 'tenant_left');
});

it('never puts a difference on the bill of the next tenant', function () {
    // Arrange
    $flat = repricedFebruary($this->world);
    decide($this->world)->assertOk();
    DB::statement('RESET ROLE');
    setDatabaseContext(['user_id' => '', 'organization_id' => '']);
    DB::table('meter_occupancy_assignments')->where('id', $flat['handover'])->update(['valid_to' => '2026-02-28', 'closing_reading' => 280]);
    DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->update(['valid_to' => '2026-02-28']);
    $next = TestRecords::meterOccupancyAssignment($flat['placement'], TestRecords::occupancy($flat['flat'], '2026-03-01',
        ['customer_id' => TestRecords::customer($this->world->ownerId)]), '2026-03-01', ['opening_reading' => 280]);

    // Act
    billMonth($this->world, $this->world->month(3, [[[...$flat, 'handover' => $next], 300, 280]]));

    // Assert
    expect(DB::table('invoices')->orderByDesc('id')->value('total'))->toBe('720.00');
    listed($this->world)->assertJsonPath('data.0.outcome', 'tenant_left');
});

describe('what a drafted rate would change', function () {
    beforeEach(function () {
        billMonth($this->world, $this->world->february([[$this->world->flat('A-1'), 280]]));
        $this->draft = fn (string $from): string => "{$this->world->url}/tariffs/".$this->postJson("{$this->world->url}/tariffs",
            ['name' => 'New', 'unit' => 'm3', 'rate' => 36, 'effective_from' => $from])->assertCreated()->json('data.id');
    });

    it('is answered without approving it', function () {
        // Arrange
        $rate = ($this->draft)('2026-02-15');

        // Act
        $response = $this->getJson("{$rate}/price-differences");

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.amount', '840.00');
        expect(DB::table('tariff_versions')->orderBy('id')->pluck('status')->all())->toBe(['approved', 'draft'])
            ->and(DB::table('tariff_versions')->whereNotNull('effective_to')->count())->toBe(0);
    });

    it('is nothing for a rate after the issued days', function () {
        // Arrange
        $rate = ($this->draft)('2026-03-01');

        // Act
        $response = $this->getJson("{$rate}/price-differences");

        // Assert
        $response->assertOk()->assertJsonCount(0, 'data');
    });

    it('is not for who may not approve it', function () {
        // Arrange
        $rate = ($this->draft)('2026-02-15');
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->getJson("{$rate}/price-differences");

        // Assert
        $response->assertForbidden();
    });
});
