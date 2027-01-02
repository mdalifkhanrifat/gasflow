<?php

/**
 * A customer finds their own bills with the meter number and their mobile
 * number together (V7.84). The February bill is 3000 BDT: 100 m3 at 30.
 */

use App\Actions\Portal\FindCustomerBills;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    // A bill of the month for the customer in a new world or this one.
    $this->bill = fn (int $month, int $customerId, string $meter = 'M-77', string $make = 'issuedInvoice'): int => TestRecords::{$make}(
        TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, $month), ['billing_mode' => 'authorized_meter_billing']), [
            'billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId, 'customer_id' => $customerId,
            'meter_number_snapshot' => $meter, 'invoice_no' => "V/2026{$month}/".(1 + DB::table('invoices')->count()),
        ]);
    $this->inWorld = function (array $features): void {
        $this->world = new BillingWorld($features);
        $this->rateId = $this->world->startBilling();
        $this->customerId = TestRecords::customer($this->world->ownerId, ['phone' => '01712345678']);
    };
    ($this->inWorld)(['module.billing', 'portal.guest_magic_link']);
    // A visitor: nobody is signed in and the database knows no organization.
    $this->find = function (string $meter = 'M-77', string $phone = '01712345678'): TestResponse {
        nextRequest();
        Auth::guard('web')->logout();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        return $this->postJson('/api/v1/guest/bills', ['meter_number' => $meter, 'phone' => $phone]);
    };
});

describe('a customer', function () {
    it('sees their bills, the newest first', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);
        ($this->bill)(3, $this->customerId);

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.bills.*.starts_on', ['2026-03-01', '2026-02-01'])->assertJsonPath('data.0.balance', '6000.00');
    });

    it('sees what they paid', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);
        $this->world->signIn('building.manager', $this->world->vendorId);
        $this->postJson("{$this->world->url}/payments", ['customer_id' => $this->customerId, 'amount' => 1000, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString()])->assertCreated();

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertJsonPath('data.0.paid', '1000.00')->assertJsonPath('data.0.balance', '2000.00')->assertJsonPath('data.0.entries.0.kind', 'payment');
    });

    it('sees each rate since their first bill', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);
        DB::table('tariff_versions')->where('id', $this->rateId)->update(['effective_to' => '2026-03-31']);
        $second = TestRecords::tariffVersion($this->world->assignmentId, '2026-04-01', ['tariff_code' => 'GAS', 'version_no' => 2, 'rate' => 35]);
        DB::table('tariff_versions')->where('id', $second)->update(['status' => 'approved']);

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertJsonPath('data.0.rates.*.effective_from', ['2026-04-01', '2026-01-01'])->assertJsonPath('data.0.rates.0.rate', '35.000000');
    });

    it('may write the numbers in other ways', function (string $meter, string $phone) {
        // Arrange
        ($this->bill)(2, $this->customerId);

        // Act
        $response = ($this->find)($meter, $phone);

        // Assert
        $response->assertOk();
    })->with(['small letters' => ['m-77', '01712345678'], 'with the country' => [' M-77 ', '+880 1712-345678'], 'in Bangla digits' => ['M-77', '০১৭১২৩৪৫৬৭৮']]);

    it('sees no id, phone or building', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);

        // Act
        $response = ($this->find)();

        // Assert
        expect(array_keys($response->json('data.0')))->toBe(['vendor', 'timezone', 'currency', 'billed', 'credited', 'paid', 'balance', 'entries', 'bills', 'rates'])
            ->and(array_keys($response->json('data.0.entries.0')))->toBe(['kind', 'at', 'no', 'amount', 'balance'])
            ->and($response->json('data.0.bills.0'))->not->toHaveKeys(['id', 'customer_id', 'phone']);
    });
});

describe('others', function () {
    it('find nothing unless both numbers are right', function (string $meter, string $phone) {
        // Arrange
        ($this->bill)(2, $this->customerId);

        // Act
        $response = ($this->find)($meter, $phone);

        // Assert
        $response->assertJsonValidationErrors(['meter_number' => __('billing.bills_not_found')]);
    })->with(['another phone' => ['M-77', '01812345678'], 'another meter' => ['M-78', '01712345678']]);

    it('of the same meter see their own time only', function () {
        // Arrange
        $nextId = TestRecords::customer($this->world->ownerId, ['phone' => '01899999999']);
        ($this->bill)(2, $this->customerId);
        ($this->bill)(3, $nextId);

        // Act
        $response = ($this->find)('M-77', '01899999999');

        // Assert
        $response->assertOk()->assertJsonPath('data.0.bills.*.starts_on', ['2026-03-01']);
    });

    it('find no draft', function () {
        // Arrange
        ($this->bill)(2, $this->customerId, make: 'invoice');

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertJsonValidationErrors('meter_number');
    });

    it('find nothing on a plan without the customer portal', function () {
        // Arrange
        ($this->inWorld)(['module.billing']);
        ($this->bill)(2, $this->customerId);

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertJsonValidationErrors('meter_number');
    });

    it('are in no organization afterwards', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);
        ($this->find)()->assertOk();

        // Act
        $seen = DB::table('invoices')->count();

        // Assert
        expect($seen)->toBe(0);
    });
});

describe('guessing', function () {
    it('closes the number after five wrong tries, also for the right answer', function (string $meter, string $phone) {
        // Arrange
        ($this->bill)(2, $this->customerId);
        for ($try = 1; $try <= FindCustomerBills::WRONG_TRIES; $try++) {
            ($this->find)($meter === '' ? "X-{$try}" : $meter, $phone === '' ? "0181234567{$try}" : $phone)->assertUnprocessable();
        }

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertTooManyRequests()->assertHeader('Retry-After');
    })->with(['of the phone of a meter' => ['M-77', ''], 'of the meter of a phone' => ['', '01712345678']]);

    it('opens again after a quarter of an hour', function () {
        // Arrange
        ($this->bill)(2, $this->customerId);
        for ($try = 1; $try <= FindCustomerBills::WRONG_TRIES; $try++) {
            ($this->find)('M-77', '01812345678');
        }
        $this->travel(16)->minutes();

        // Act
        $response = ($this->find)();

        // Assert
        $response->assertOk();
    });
});
