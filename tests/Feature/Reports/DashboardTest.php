<?php

/**
 * The dashboard (Phase 11C). Rahima Begum has an issued bill of 3000 BDT and
 * pays 500 in cash today.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 2), ['billing_mode' => 'authorized_meter_billing']);
    $this->invoiceId = TestRecords::issuedInvoice($cycleId, [
        'billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId, 'invoice_no' => 'V/B/202602/0001',
    ]);
    $customerId = (int) DB::table('invoices')->where('id', $this->invoiceId)->value('customer_id');
    // What the end of each request's transaction does; the test has one around it all.
    $this->commit = function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
    ($this->commit)();
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $this->postJson("{$this->world->url}/payments", [
        'customer_id' => $customerId, 'amount' => 500, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString(),
    ])->assertCreated();
    ($this->commit)();
    $this->building = basename($this->world->url);
    $this->dashboard = fn () => $this->getJson('/api/v1/dashboard');
    $this->kinds = fn (): array => array_column(($this->dashboard)()->assertOk()->json('data.attention.items'), 'count', 'kind');
});

dataset('dashboard layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('the money', function () {
    it('has what came in this month and what is owed', function () {
        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.money.collected', '500.00')->assertJsonPath('data.money.due', '2500.00')->assertJsonPath('data.money.overdue', '0.00');
    });

    it('has twelve months to this one', function () {
        // Act
        $months = ($this->dashboard)()->assertOk()->json('data.money.months');

        // Assert
        expect($months)->toHaveCount(12)->and($months[11])->toBe(['month' => now('Asia/Dhaka')->format('Y-m'), 'billed' => '3000.00', 'collected' => '500.00']);
    });

    it('counts the bills by status and lists the latest', function () {
        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.money.statuses', ['paid' => 0, 'partially_paid' => 1, 'issued' => 0, 'overdue' => 0])
            ->assertJsonPath('data.money.recent.0.number', 'V/B/202602/0001')->assertJsonPath('data.money.recent.0.building.id', $this->building);
    });
});

describe('what waits for somebody', function () {
    it('names an overdue bill with its building', function () {
        // Arrange
        DB::statement('RESET ROLE');
        DB::table('invoices')->where('id', $this->invoiceId)->update(['due_at' => now()->subDay()]);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.attention.items.0.kind', 'overdue')->assertJsonPath('data.attention.items.0.count', 1)
            ->assertJsonPath('data.attention.items.0.building.id', $this->building)->assertJsonPath('data.money.overdue', '2500.00');
    });

    it('has a reading period whose month is over', function () {
        // Arrange
        DB::statement('RESET ROLE');
        TestRecords::readingPeriod($this->world->buildingId, 3);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $kinds = ($this->kinds)();

        // Assert
        expect($kinds)->toHaveKey('readings_late', 1);
    });
});

describe('who sees what', function () {
    it('shows a manager their own building', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.places.buildings', 1)->assertJsonPath('data.money.due', '2500.00');
    })->with('dashboard layers');

    it('keeps the vendor\'s money from the building\'s owner', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.money', null)->assertJsonPath('data.places.buildings', 1);
    })->with('dashboard layers');

    it('keeps the money from who reads no billing', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('building.caretaker', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.money', null);
        expect(($this->kinds)())->not->toHaveKeys(['overdue', 'bills']);
    })->with('dashboard layers');

    it('shows the platform\'s staff their subscriptions without an organization', function () {
        // Arrange
        DB::statement('RESET ROLE');
        $user = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        nextRequest();
        $this->actingAs($user);
        useAppRole();

        // Act
        $response = ($this->dashboard)();

        // Assert
        $response->assertOk()->assertJsonPath('data.money', null)->assertJsonPath('data.places', null)->assertJsonPath('data.platform.subscriptions', 1);
    });
});
