<?php

/**
 * The books as the admin reads and closes them (Phase 9G). The customer pays
 * 500 BDT as an advance on the 10th of last month, and 100 more today.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $flat = $this->world->flat('A-1');
    $customerId = (int) DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id');
    $periodId = $this->world->february([[$flat, 20]]);
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    foreach (['approved', 'issued'] as $status) {
        $this->putJson("{$cycle}/status", ['status' => $status, 'reason' => 'Checked'])->assertOk();
    }
    $today = now('Asia/Dhaka');
    $this->lastMonth = $today->startOfMonth()->subMonthNoOverflow()->format('Y-m');
    $this->thisMonth = $today->format('Y-m');
    // What the end of each request's transaction does; the test has one around it all.
    $this->commit = function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
    foreach ([[500, "{$this->lastMonth}-10"], [100, $today->toDateString()]] as [$amount, $day]) {
        $this->payment = $this->postJson("{$this->world->url}/payments", ['customer_id' => $customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => $day, 'allocations' => []])
            ->assertCreated()->json('data.id');
    }
    ($this->commit)();
    $this->balance = fn (?string $month = null) => $this->getJson('/api/v1/ledger/trial-balance'.($month === null ? '' : "?month={$month}"));
    $this->account = fn (string $month, string $purpose): array => collect(($this->balance)($month)->assertOk()->json('data.accounts'))->firstWhere('purpose', $purpose);
});

describe('the trial balance', function () {
    it('has what each account held in the month', function () {
        // Act
        $cash = ($this->account)($this->thisMonth, 'cash');

        // Assert
        expect($cash)->toBe(['purpose' => 'cash', 'code' => '1000', 'opening' => '500.00', 'debit' => '100.00', 'credit' => '0.00', 'closing' => '600.00']);
    });

    it('has every account and as much debit as credit', function () {
        // Act
        $accounts = collect(($this->balance)()->assertOk()->json('data.accounts'));

        // Assert
        expect($accounts)->toHaveCount(11)->and($accounts->sum('debit'))->toEqual($accounts->sum('credit'))->and(round($accounts->sum('closing'), 2))->toEqual(0);
    });

    it('is of this month unless another is asked for', function () {
        // Act
        $response = ($this->balance)();

        // Assert
        $response->assertJsonPath('data.month', $this->thisMonth)->assertJsonPath('data.closed', false)
            ->assertJsonPath('meta.months', [$this->thisMonth, $this->lastMonth])->assertJsonPath('meta.closable', $this->lastMonth)->assertJsonPath('meta.gaps', 0);
    });

    it('is of the own organization alone', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = ($this->balance)($this->thisMonth);

        // Assert
        $response->assertOk()->assertJsonPath('meta.months', []);
        expect(collect($response->json('data.accounts'))->pluck('closing')->unique()->all())->toBe(['0.00']);
    })->with(['under row-level security' => [true], 'by the code alone' => [false]]);

    it('is refused without the permission', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        ($this->balance)()->assertForbidden();
    });

    it('needs a real month', function () {
        // Act & Assert
        ($this->balance)('2026-13')->assertJsonValidationErrors('month');
    });
});

describe('the entries of an account', function () {
    it('say what each was written for', function () {
        // Act
        $response = $this->getJson("/api/v1/ledger/accounts/cash/entries?month={$this->thisMonth}");

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'payment')->assertJsonPath('data.0.debit', '100.00')->assertJsonPath('data.0.reversed', false)
            ->assertJsonPath('data.0.payment_id', $this->payment)->assertJsonPath('data.0.number', DB::table('payments')->where('public_id', $this->payment)->value('payment_no'))
            ->assertJsonPath('data.0.customer', DB::table('invoices')->value('customer_name_snapshot'));
    });

    it('show money taken back as its own entry', function () {
        // Arrange
        $this->putJson("{$this->world->url}/payments/{$this->payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();
        ($this->commit)();

        // Act
        $response = $this->getJson("/api/v1/ledger/accounts/cash/entries?month={$this->thisMonth}&sort=-credit");

        // Assert
        $response->assertJsonCount(2, 'data')->assertJsonPath('data.0.kind', 'payment')->assertJsonPath('data.0.reversed', true)->assertJsonPath('data.0.credit', '100.00')
            ->assertJsonPath('data.0.payment_id', $this->payment);
    });

    it('are found by the number of the bill', function () {
        // Arrange
        $number = DB::table('invoices')->value('invoice_no');

        // Act
        $response = $this->getJson("/api/v1/ledger/accounts/receivable/entries?month={$this->thisMonth}&search=".urlencode($number));

        // Assert
        $response->assertJsonCount(1, 'data')->assertJsonPath('data.0.number', $number);
    });

    it('are of the own organization alone', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act & Assert
        $this->getJson("/api/v1/ledger/accounts/cash/entries?month={$this->thisMonth}")->assertOk()->assertJsonCount(0, 'data');
    })->with(['under row-level security' => [true], 'by the code alone' => [false]]);

    it('are refused without the permission', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        $this->getJson("/api/v1/ledger/accounts/cash/entries?month={$this->thisMonth}")->assertForbidden();
    });
});

describe('closing a month', function () {
    beforeEach(function () {
        $this->close = fn (string $month) => $this->postJson('/api/v1/ledger/closings', ['month' => $month]);
    });

    it('closes the next one', function () {
        // Act
        $response = ($this->close)($this->lastMonth);

        // Assert
        $response->assertCreated()->assertJsonPath('data.month', $this->lastMonth);
        ($this->balance)($this->lastMonth)->assertJsonPath('data.closed', true)->assertJsonPath('meta.closable', null);
    });

    it('refuses any other', function (Closure $month) {
        // Act & Assert
        ($this->close)($month->call($this))->assertJsonValidationErrors(['month' => __('ledger.not_next')]);
    })->with([
        'not over' => [fn () => $this->thisMonth],
        'before the first entry' => [fn () => '2026-01'],
        'closed already' => [function () {
            ($this->close)($this->lastMonth)->assertCreated();

            return $this->lastMonth;
        }],
    ]);

    it('refuses while something is missing in the books', function () {
        // Arrange
        $this->putJson("{$this->world->url}/payments/{$this->payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();

        // Act & Assert
        ($this->close)($this->lastMonth)->assertJsonValidationErrors(['month' => __('ledger.incomplete')]);
    });

    it('is refused without the permission', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        ($this->close)($this->lastMonth)->assertForbidden();
    });
});
