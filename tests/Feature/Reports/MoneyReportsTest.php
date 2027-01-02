<?php

/**
 * The cash book and the arrears (Phase 11B). Rahima Begum has a bill of
 * 3000 BDT and pays 500 in cash on the 10th of last month, and 100 today.
 */

use App\Services\Tenancy\TenantChoice;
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
    $this->customerId = (int) DB::table('invoices')->where('id', $this->invoiceId)->value('customer_id');
    // What the end of each request's transaction does; the test has one around it all.
    $this->commit = function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
    ($this->commit)();
    $today = now('Asia/Dhaka');
    $this->lastMonth = $today->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    $this->thisMonth = $today->format('Y-m');
    $this->world->signIn('organization.admin', $this->world->vendorId);
    foreach ([[500, "{$this->lastMonth}-10"], [100, $today->toDateString()]] as [$amount, $day]) {
        $this->payment = $this->postJson("{$this->world->url}/payments", ['customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => $day])
            ->assertCreated()->json('data.id');
    }
    ($this->commit)();
    $this->building = basename($this->world->url);
    $this->book = fn (array $query = []) => $this->getJson('/api/v1/reports/cash-book?'.http_build_query($query));
    $this->arrears = fn (array $query = []) => $this->getJson('/api/v1/reports/arrears?'.http_build_query($query));
    $this->dueBefore = function (int $days): void {
        DB::statement('RESET ROLE');
        DB::table('invoices')->where('id', $this->invoiceId)->update(['due_at' => now()->subDays($days)]);
        $this->world->signIn('organization.admin', $this->world->vendorId);
    };
});

dataset('report layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('the cash book', function () {
    it('has the balance after each entry of the month', function () {
        // Act
        $response = ($this->book)(['month' => $this->thisMonth]);

        // Assert
        $response->assertOk()->assertJsonPath('data.opening', '500.00')->assertJsonPath('data.in', '100.00')->assertJsonPath('data.out', '0.00')
            ->assertJsonPath('data.closing', '600.00')->assertJsonPath('data.entries.*.balance', ['600.00'])->assertJsonPath('data.entries.0.customer', 'Rahima Begum');
    });

    it('is of cash in this month unless another is asked for', function () {
        // Act
        $response = ($this->book)();

        // Assert
        $response->assertOk()->assertJsonPath('data.month', $this->thisMonth)->assertJsonPath('data.account', 'cash');
    });

    it('closes as the trial balance does after a payment is taken back', function () {
        // Arrange
        $this->putJson("{$this->world->url}/payments/{$this->payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();
        ($this->commit)();
        $cash = collect($this->getJson('/api/v1/ledger/trial-balance')->assertOk()->json('data.accounts'))->firstWhere('purpose', 'cash');

        // Act
        $response = ($this->book)();

        // Assert
        $response->assertOk()->assertJsonPath('data.closing', $cash['closing'])->assertJsonPath('data.closing', '500.00');
    });

    it('keeps the bank apart from the cash', function () {
        // Act
        $response = ($this->book)(['account' => 'bank']);

        // Assert
        $response->assertOk()->assertJsonPath('data.closing', '0.00')->assertJsonPath('data.entries', []);
    });

    it('refuses an account that holds no money', function () {
        // Act
        $response = ($this->book)(['account' => 'gas_sales']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('account');
    });
});

describe('the arrears', function () {
    it('puts what is due under its age', function (int $days, string $age) {
        // Arrange
        ($this->dueBefore)($days);

        // Act
        $response = ($this->arrears)();

        // Assert
        $response->assertOk()->assertJsonPath("data.customers.0.ages.{$age}", '2400.00')->assertJsonPath('data.totals.total', '2400.00')
            ->assertJsonPath('data.customers.0.name', 'Rahima Begum')->assertJsonPath('data.customers.0.bills', 1);
    })->with([
        'due today' => [0, 'not_due'],
        'a day late' => [1, 'days_30'],
        '30 days' => [30, 'days_30'],
        '31 days' => [31, 'days_60'],
        '61 days' => [61, 'days_90'],
        '91 days' => [91, 'older'],
    ]);

    it('adds up to the receivable account of the ledger', function () {
        // Arrange
        $receivable = collect($this->getJson('/api/v1/ledger/trial-balance')->assertOk()->json('data.accounts'))->firstWhere('purpose', 'receivable');

        // Act
        $response = ($this->arrears)();

        // Assert
        $response->assertOk()->assertJsonPath('data.totals.total', $receivable['closing']);
    });

    it('leaves out who owes nothing', function () {
        // Arrange
        $this->postJson("{$this->world->url}/payments", ['customer_id' => $this->customerId, 'amount' => 2400, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString()])->assertCreated();

        // Act
        $response = ($this->arrears)();

        // Assert
        $response->assertOk()->assertJsonPath('data.customers', [])->assertJsonPath('data.totals.total', '0.00');
    });
});

describe('who reads the reports', function () {
    it('shows a manager their own building', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = ($this->arrears)();

        // Assert
        $response->assertOk()->assertJsonPath('meta.buildings.*.id', [$this->building])->assertJsonPath('data.totals.total', '2400.00');
    })->with('report layers');

    it('keeps another building of the organization from a manager', function (string $report, bool $rowLevelSecurity) {
        // Arrange
        $user = $this->world->member(null, $this->world->vendorId);
        $membershipId = (int) DB::table('organization_memberships')->where('user_id', $user->id)->value('id');
        TestRecords::buildingRole($membershipId, TestRecords::building($this->world->vendorId), 'building.manager');
        nextRequest();
        $this->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->world->vendorId, 'building_id' => null]]);
        if ($rowLevelSecurity) {
            useAppRole();
        }

        // Act
        $all = ($this->{$report})();
        $one = ($this->{$report})(['building' => $this->building]);

        // Assert
        $all->assertOk()->assertJsonPath('meta.buildings', [])->assertJsonPath($report === 'book' ? 'data.closing' : 'data.totals.total', '0.00');
        $one->assertNotFound();
    })->with(['book', 'arrears'])->with('report layers');

    it('keeps the vendor\'s money from the building\'s owner', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = ($this->book)();

        // Assert
        $response->assertOk()->assertJsonPath('data.closing', '0.00')->assertJsonPath('meta.buildings', []);
    });

    it('refuses who reads no billing', function (string $report) {
        // Arrange
        $this->world->signIn('building.caretaker', $this->world->vendorId);

        // Act
        $response = ($this->{$report})();

        // Assert
        $response->assertForbidden();
    })->with(['book', 'arrears']);
});
