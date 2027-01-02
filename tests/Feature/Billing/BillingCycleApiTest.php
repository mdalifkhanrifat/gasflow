<?php

/**
 * Drafting the bills of a month, calculating them again and reading them
 * (Phase 8B-2, V7.62).
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->url = $this->world->url.'/billing-cycles';
});

dataset('billing layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** February with two billed flats, drafted by the vendor's building manager, who stays signed in. */
function draftFebruary(BillingWorld $world, bool $rowLevelSecurity = true): int
{
    $world->startBilling();
    $periodId = $world->february([[$world->flat('A-1'), 20], [$world->flat('A-2'), 10]]);
    $world->signIn('building.manager', $world->vendorId, $rowLevelSecurity);

    return test()->postJson("{$world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
}

/** Arranged as gasflow_test, whoever is signed in. */
function arrange(Closure $change): void
{
    DB::statement('RESET ROLE');
    $change();
    useAppRole();
}

describe('billing a month', function () {
    it('drafts the bills and waits for review', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->startBilling();
        $periodId = $this->world->february([[$this->world->flat('A-1'), 20], [$this->world->flat('A-2'), 10]]);
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, ['reading_period_id' => $periodId]);

        // Assert
        $response->assertCreated()->assertJson([
            'data' => ['reading_period_id' => $periodId, 'year' => 2026, 'month' => 2, 'starts_on' => '2026-02-01', 'ends_on' => '2026-02-28',
                'due_on' => '2026-03-15', 'status' => 'review', 'invoices' => 2, 'total' => '900.00'],
            'meta' => ['drafted' => 2, 'voided' => 0],
        ]);
    })->with('billing layers');

    it('numbers the bills after the vendor, the building and the month', function () {
        // Arrange & Act
        draftFebruary($this->world);

        // Assert
        $prefix = DB::table('organizations')->where('id', $this->world->vendorId)->value('code').'/'
            .DB::table('buildings')->where('id', $this->world->buildingId)->value('code').'/202602/';
        expect(DB::table('invoices')->orderBy('invoice_no')->pluck('invoice_no')->all())->toBe([$prefix.'0001', $prefix.'0002']);
    });

    it('writes bills that can be approved', function () {
        // Arrange
        draftFebruary($this->world);
        DB::statement('RESET ROLE');

        // Act
        $approved = DB::table('invoices')->update(['status' => 'approved']);

        // Assert
        expect($approved)->toBe(2);
    });

    it('refuses a month', function (Closure $arrange, string $message) {
        // Arrange
        $periodId = $arrange($this->world);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, ['reading_period_id' => $periodId])->assertUnprocessable()
            ->assertJsonValidationErrors(['reading_period_id' => __("billing.{$message}")]);
    })->with([
        'without approved readings' => [fn (BillingWorld $world) => TestRecords::readingPeriod($world->buildingId, 2), 'blocker_period_not_approved'],
        'without a schedule' => [fn (BillingWorld $world) => $world->february([]), 'blocker_no_schedule'],
        'with nothing to bill' => [function (BillingWorld $world): int {
            $world->startBilling();

            return $world->february([]);
        }, 'nothing_to_bill'],
        'that is billed' => [function (BillingWorld $world): int {
            $world->startBilling();
            $periodId = $world->february([[$world->flat('A-1'), 20]]);
            TestRecords::billingCycle($periodId);

            return $periodId;
        }, 'cycle_exists'],
    ]);

    it('refuses a period of another building', function () {
        // Arrange
        $periodId = TestRecords::approvedReadingPeriod();
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        test()->postJson($this->url, ['reading_period_id' => $periodId])->assertUnprocessable()->assertJsonValidationErrors('reading_period_id');
    });

    it('is not found for who may not bill the building', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->postJson($this->url, ['reading_period_id' => 1])->assertNotFound();
    })->with([['organization.vendor_staff', 'vendorId'], ['organization.admin', 'ownerId']])->with('billing layers');
});

describe('calculating again', function () {
    it('keeps the bills that still say the same', function (bool $rowLevelSecurity) {
        // Arrange
        $cycleId = draftFebruary($this->world, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$cycleId}/calculation");

        // Assert
        $response->assertOk()->assertJson(['data' => ['invoices' => 2, 'total' => '900.00'], 'meta' => ['drafted' => 0, 'voided' => 0]]);
    })->with('billing layers');

    it('voids a changed draft and makes it anew', function () {
        // Arrange
        $cycleId = draftFebruary($this->world);
        arrange(fn () => $this->world->charge('SERVICE', 'fixed_per_invoice', 100));

        // Act
        $response = test()->putJson("{$this->url}/{$cycleId}/calculation");

        // Assert
        $response->assertOk()->assertJson(['data' => ['invoices' => 2, 'total' => '1100.00'], 'meta' => ['drafted' => 2, 'voided' => 2]]);
    });

    it('leaves an approved bill alone', function () {
        // Arrange
        $cycleId = draftFebruary($this->world);
        arrange(function () {
            DB::table('invoices')->where('flat_code_snapshot', 'A-1')->update(['status' => 'approved']);
            $this->world->charge('SERVICE', 'fixed_per_invoice', 100);
        });

        // Act
        $response = test()->putJson("{$this->url}/{$cycleId}/calculation");

        // Assert
        $response->assertOk()->assertJson(['data' => ['invoices' => 2, 'total' => '1000.00'], 'meta' => ['drafted' => 1, 'voided' => 1]]);
    });

    it('makes a voided bill anew', function () {
        // Arrange
        $cycleId = draftFebruary($this->world);
        arrange(fn () => DB::table('invoices')->where('flat_code_snapshot', 'A-1')->update(['status' => 'void']));

        // Act
        $response = test()->putJson("{$this->url}/{$cycleId}/calculation");

        // Assert
        $response->assertOk()->assertJson(['data' => ['invoices' => 2, 'total' => '900.00'], 'meta' => ['drafted' => 1, 'voided' => 0]]);
    });

    it('stops once the cycle is approved', function () {
        // Arrange
        $cycleId = draftFebruary($this->world);
        arrange(function () use ($cycleId) {
            DB::table('invoices')->update(['status' => 'approved']);
            TestRecords::moveBillingCycle($cycleId, 'approved');
        });

        // Act & Assert
        test()->putJson("{$this->url}/{$cycleId}/calculation")->assertUnprocessable()->assertJsonValidationErrors(['cycle' => __('billing.cycle_not_in_review')]);
    });

    it('is not found for who only reads the bills', function (string $role, string $organization) {
        // Arrange
        $cycleId = draftFebruary($this->world);
        $this->world->signIn($role, $this->world->{$organization});

        // Act & Assert
        test()->putJson("{$this->url}/{$cycleId}/calculation")->assertNotFound();
    })->with([['organization.vendor_staff', 'vendorId'], ['organization.admin', 'ownerId']]);
});

describe('reading the bills', function () {
    it('shows the cycles to the vendor and the owner', function (string $role, string $organization, bool $manages, bool $rowLevelSecurity) {
        // Arrange
        $cycleId = draftFebruary($this->world);
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        test()->getJson($this->url)->assertOk()->assertJsonPath('data.0.id', $cycleId)->assertJsonPath('data.0.invoices', 2)->assertJsonPath('meta.manages', $manages);
        test()->getJson("{$this->url}/{$cycleId}")->assertOk()->assertJsonPath('data.total', '900.00')->assertJsonPath('meta.manages', $manages);
    })->with([['building.manager', 'vendorId', true], ['organization.vendor_staff', 'vendorId', false], ['organization.admin', 'ownerId', false]])->with('billing layers');

    it('finds an invoice by its customer and shows its lines', function (bool $rowLevelSecurity) {
        // Arrange
        $cycleId = draftFebruary($this->world, $rowLevelSecurity);

        // Act
        $list = test()->getJson("{$this->url}/{$cycleId}/invoices?search=of%20A-2");
        $invoice = test()->getJson("{$this->world->url}/invoices/{$list->json('data.0.id')}");

        // Assert
        $list->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.lines');
        $invoice->assertOk()->assertJson(['data' => [
            'customer' => 'Occupant of A-2', 'flat' => 'A-2', 'status' => 'draft', 'total' => '300.00', 'issued_at' => null,
            'lines' => [['type' => 'gas_charge', 'from' => '2026-02-01', 'to' => '2026-02-28', 'quantity' => '10.000000', 'rate' => '30.000000', 'total' => '300.00']],
        ]]);
    })->with('billing layers');

    it('gives each bill of a month with its lines to print', function (bool $rowLevelSecurity) {
        // Arrange
        $cycleId = draftFebruary($this->world, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->url}/{$cycleId}/invoices?include=lines");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.lines.0.total', ['600.00', '300.00'])->assertJsonPath('data.*.due', ['600.00', '300.00']);
    })->with('billing layers');

    it('lists every month of the building, the newest first', function (bool $rowLevelSecurity) {
        // Arrange
        draftFebruary($this->world);
        arrange(function () {
            $marchId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 3));
            TestRecords::invoice($marchId, ['customer_name_snapshot' => 'Of March']);
        });
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->world->url}/invoices");

        // Assert
        $response->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.customer', 'Of March')->assertJsonPath('data.0.starts_on', '2026-03-01');
    })->with('billing layers');

    it('hides another vendor\'s invoices', function (bool $rowLevelSecurity) {
        // Arrange
        $cycleId = draftFebruary($this->world);
        $publicId = DB::table('invoices')->value('public_id');
        DB::statement('RESET ROLE');
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-28', 'status' => 'ended']);
        $nextId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $nextId, ['access_role' => 'gas_vendor']);
        TestRecords::vendorAssignment($this->world->buildingId, '2026-03-01', ['vendor_organization_id' => $nextId]);
        $this->world->signIn('organization.admin', $nextId, $rowLevelSecurity);

        // Act & Assert
        test()->getJson("{$this->world->url}/invoices/{$publicId}")->assertNotFound();
        test()->getJson("{$this->world->url}/invoices")->assertOk()->assertJsonCount(0, 'data');
        expect(test()->getJson("{$this->url}/{$cycleId}/invoices")->json('data') ?? [])->toBe([]);
    })->with('billing layers');

    it('is not found without billing.view', function () {
        // Arrange
        $cycleId = draftFebruary($this->world);
        $this->world->signIn('building.caretaker', $this->world->ownerId);

        // Act & Assert
        test()->getJson($this->url)->assertNotFound();
        test()->getJson("{$this->url}/{$cycleId}/invoices")->assertNotFound();
    });
});
