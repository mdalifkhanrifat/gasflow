<?php

/**
 * The ledger posts by itself at COMMIT (Phase 9F, V7.76). The February bill is
 * 600 BDT: 20 m3 at 30.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $flat = $this->world->flat('A-1');
    $this->customerId = (int) DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id');
    $periodId = $this->world->february([[$flat, 20]]);
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $this->cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    $this->putJson("{$this->cycle}/status", ['status' => 'approved', 'reason' => 'Checked'])->assertOk();
    $this->issue = fn () => $this->putJson("{$this->cycle}/status", ['status' => 'issued', 'reason' => 'Checked'])->assertOk();
    $this->today = now('Asia/Dhaka')->toDateString();
    // What the end of the request's transaction does; the test has one around it all.
    $this->commit = function (): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
    };
    // Receives money of the customer; gives the URL of the payment.
    $this->pay = fn (float $amount, array $with = []): string => "{$this->world->url}/payments/".$this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => $this->today, ...$with,
    ])->assertCreated()->json('data.id');
    $this->takeBack = fn (string $payment) => $this->putJson("{$payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();
    // Purpose => debit less credit of everything posted.
    $this->balances = fn (): array => DB::table('ledger_posted_lines as l')->join('financial_accounts as a', 'a.id', '=', 'l.account_id')
        ->groupBy('a.purpose')->orderBy('a.purpose')->selectRaw('a.purpose, sum(l.debit - l.credit) as balance')->pluck('balance', 'purpose')->all();
    $this->journals = fn (): array => DB::table('financial_journals')->where('status', 'posted')->orderBy('id')->pluck('source_type')->all();
    $this->gaps = fn (): array => DB::select('select source_type, gap from ledger_gaps(?) order by source_type', [$this->world->vendorId]);
});

describe('posting', function () {
    it('has a bill once it is issued', function () {
        // Arrange
        ($this->commit)();
        $before = ($this->journals)();

        // Act
        ($this->issue)();
        ($this->commit)();

        // Assert
        expect($before)->toBe([])->and(($this->balances)())->toBe(['gas_sales' => '-600.00', 'receivable' => '600.00']);
    });

    it('has money and the bill it is on, whoever receives it', function (string $role) {
        // Arrange
        ($this->issue)();
        ($this->commit)();
        $this->world->signIn($role, $this->world->vendorId);

        // Act
        ($this->pay)(1000);
        ($this->commit)();

        // Assert
        expect(($this->balances)())->toBe(['advances' => '-400.00', 'cash' => '1000.00', 'gas_sales' => '-600.00', 'receivable' => '0.00'])
            ->and(DB::table('financial_journals')->where('source_type', 'payment')->value('posted_by'))->toBe(auth()->id());
    })->with(['building.manager', 'organization.admin']);

    it('has a credit note, a refund and a write-off', function () {
        // Arrange
        ($this->issue)();
        $invoice = DB::table('invoices')->first();
        $payment = ($this->pay)(500, ['allocations' => []]);
        $this->postJson("{$payment}/refunds", ['amount' => 200, 'reason' => 'Moves out'])->assertCreated();
        $refund = "{$this->world->url}/refunds/".DB::table('refunds')->value('id').'/status';
        ($this->commit)();

        // Act
        $this->putJson($refund, ['status' => 'approved'])->assertOk();
        $this->putJson($refund, ['status' => 'completed', 'method' => 'cash', 'given_on' => $this->today])->assertOk();
        DB::table('credit_notes')->where('id', TestRecords::creditNote($invoice->id, ['amount' => 100]))->update(['status' => 'approved']);
        $this->putJson("{$this->world->url}/invoices/{$invoice->public_id}/status", ['status' => 'written_off', 'reason' => 'Gone'])->assertOk();
        ($this->commit)();

        // Assert
        expect(($this->balances)())->toBe(['advances' => '-300.00', 'cash' => '300.00', 'credits_given' => '100.00', 'gas_sales' => '-600.00', 'receivable' => '0.00', 'written_off' => '500.00']);
    });

    it('writes each source once', function () {
        // Arrange
        ($this->issue)();
        ($this->commit)();

        // Act
        ($this->pay)(100);
        ($this->commit)();
        ($this->pay)(500);
        ($this->commit)();

        // Assert
        expect(array_count_values(($this->journals)()))->toBe(['invoice' => 1, 'payment' => 2, 'payment_allocation' => 2]);
    });
});

describe('money taken back', function () {
    it('is reversed in the books', function () {
        // Arrange
        ($this->issue)();
        $payment = ($this->pay)(600);
        ($this->commit)();

        // Act
        ($this->takeBack)($payment);
        ($this->commit)();

        // Assert
        expect(($this->balances)())->toBe(['advances' => '0.00', 'cash' => '0.00', 'gas_sales' => '-600.00', 'receivable' => '600.00'])
            ->and(DB::table('financial_transactions')->where('transaction_type', 'reversal')->count())->toBe(2)
            ->and(($this->gaps)())->toBe([]);
    });

    it('before it was posted leaves nothing in them', function () {
        // Arrange
        ($this->issue)();

        // Act
        ($this->takeBack)(($this->pay)(600));
        ($this->commit)();

        // Assert
        expect(($this->journals)())->toBe(['invoice']);
    });
});

describe('a month', function () {
    beforeEach(function () {
        $this->month = now('Asia/Dhaka')->startOfMonth()->subMonthNoOverflow();
        $this->close = fn (): bool => DB::table('ledger_closings')->insert(['organization_id' => $this->world->vendorId, 'month' => $this->month->toDateString()]);
    });

    it('is not closed while something is not in the books', function () {
        // Arrange
        ($this->issue)();

        // Act & Assert
        expect($this->close)->toThrow(QueryException::class, '1 entries are not in the books, as invoice');
    });

    it('that is closed gets nothing more: that is on the first open day', function () {
        // Arrange
        ($this->issue)();
        ($this->commit)();
        ($this->close)();

        // Act
        ($this->pay)(50, ['received_on' => $this->month->addDays(9)->toDateString()]);
        ($this->commit)();

        // Assert
        expect(DB::table('financial_journals')->where('source_type', 'payment')->value('journal_date'))->toBe($this->month->addMonthNoOverflow()->toDateString());
    });
});

describe('the list of gaps', function () {
    it('has what is not posted, and posting it fills the gap', function () {
        // Arrange
        ($this->issue)();
        $before = ($this->gaps)();

        // Act
        DB::select('select settle_ledger(source_type, source_id) from ledger_gaps(?)', [$this->world->vendorId]);

        // Assert
        expect($before)->toEqual([(object) ['source_type' => 'invoice', 'gap' => 'not_posted']])->and(($this->gaps)())->toBe([]);
    });

    it('has what is not reversed', function () {
        // Arrange
        ($this->issue)();
        $payment = ($this->pay)(100, ['allocations' => []]);
        ($this->commit)();

        // Act
        ($this->takeBack)($payment);

        // Assert
        expect(($this->gaps)())->toEqual([(object) ['source_type' => 'payment', 'gap' => 'not_reversed']]);
    });
});

it('gives a transaction a public id as the application does', function () {
    // Act
    $id = DB::scalar('select new_public_id()');

    // Assert
    expect(Str::isUlid(strtoupper($id)))->toBeTrue()->and(Carbon::createFromId($id)->diffInMinutes(now(), true))->toBeLessThan(1);
});

it('keeps one plan for all the bills of a month (V7.77)', function () {
    // Act
    $settings = DB::scalar("select proconfig::text from pg_proc where proname = 'settle_ledger'");

    // Assert: a CREATE OR REPLACE without it makes each bill three times slower
    expect($settings)->toBe('{plan_cache_mode=force_generic_plan}');
});
