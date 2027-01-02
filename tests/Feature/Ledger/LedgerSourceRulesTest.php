<?php

/**
 * The ledger says what its sources are (Phase 9E, V7.75). The February bill is
 * 933.33 BDT: 20 m3 at 30 and the first of three installments of 333.33.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $flat = $this->world->flat('A-1');
    $this->customerId = (int) DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id');
    $agreementId = TestRecords::installationAgreement($this->world->buildingId, [
        'flat_id' => $flat['flat'], 'customer_id' => $this->customerId, 'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-02-10',
    ]);
    DB::insert('insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
        select a.id, a.building_id, s.* from installation_agreements a, installation_schedule(a.principal_amount, a.installment_count, a.start_date) s where a.id = ?', [$agreementId]);
    DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']);
    $periodId = $this->world->february([[$flat, 20]]);
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    foreach (['approved', 'issued'] as $status) {
        $this->putJson("{$cycle}/status", ['status' => $status, 'reason' => 'Checked'])->assertOk();
    }
    $this->invoice = DB::table('invoices')->first();
    $this->today = now('Asia/Dhaka')->toDateString();
    // A payment of the customer; gives its id.
    $this->pay = fn (float $amount, array $with = []): int => (int) DB::table('payments')->where('public_id', $this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => $this->today, ...$with,
    ])->assertCreated()->json('data.id'))->value('id');
    // What the source is in the books: purpose => debit less credit.
    $this->entry = fn (string $type, int $id): array => array_column(DB::select('select purpose, debit - credit as amount from ledger_entry(?, ?) order by debit desc, purpose', [$type, $id]), 'amount', 'purpose');
    $this->lastId = fn (string $table): int => (int) DB::table($table)->max('id');
    // Posts the source as the signed-in user, its journal and lines changed as asked; gives the journal.
    $this->post = function (string $type, int $id, array $journal = [], ?Closure $line = null, array $transaction = []): int {
        DB::select('select open_ledger_accounts(?)', [$this->world->vendorId]);
        $entry = DB::select('select * from ledger_entry(?, ?)', [$type, $id]);
        $head = $entry[0] ?? DB::selectOne("select ? as building_id, ? as customer_id, null as invoice_id, null as payment_id, 'invoice_issued' as transaction_type, current_date as occurred_on", [$this->world->buildingId, $this->customerId]);
        $journalId = TestRecords::journal($this->world->vendorId, ['building_id' => $head->building_id, 'source_type' => $type, 'source_id' => $id,
            'journal_date' => DB::scalar('select ledger_day(?, ?)', [$this->world->vendorId, $head->occurred_on]), ...$journal]);
        foreach ($entry as $row) {
            $row = $line === null ? $row : $line($row);
            TestRecords::journalLine($journalId, (int) DB::table('financial_accounts')->where('purpose', $row->purpose)->value('id'), $row->debit - $row->credit,
                ['building_id' => $row->building_id, 'customer_id' => $row->customer_id, 'invoice_id' => $row->invoice_id]);
        }
        DB::table('financial_journals')->where('id', $journalId)->update(['status' => 'posted', 'posted_at' => now()]);
        TestRecords::financialTransaction($journalId, ['transaction_type' => $head->transaction_type, 'customer_id' => $head->customer_id, 'invoice_id' => $head->invoice_id, 'payment_id' => $head->payment_id, ...$transaction]);
        // Not ALL: the ledger would post the other sources by itself (V7.76).
        DB::statement('SET CONSTRAINTS ct_journal_balance_on_header, ct_journal_balance_on_lines, ct_posted_journal_requires_transaction, ct_transaction_journal_exists_once IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return $journalId;
    };
    // Closes a month in a transaction of its own: what came before is posted.
    $this->close = function (string $month): void {
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        DB::table('ledger_closings')->insert(['organization_id' => $this->world->vendorId, 'month' => $month]);
    };
});

describe('an entry', function () {
    it('has the income of a bill by what it is for', function () {
        // Act & Assert
        expect(($this->entry)('invoice', $this->invoice->id))->toBe(['receivable' => '933.33', 'gas_sales' => '-600.00', 'installation_income' => '-333.33']);
    });

    it('has a payment as an advance until it is on a bill', function () {
        // Act
        $paymentId = ($this->pay)(1000);

        // Assert
        expect(($this->entry)('payment', $paymentId))->toBe(['cash' => '1000.00', 'advances' => '-1000.00'])
            ->and(($this->entry)('payment_allocation', ($this->lastId)('payment_allocations')))->toBe(['advances' => '933.33', 'receivable' => '-933.33']);
    });

    it('has the account of the payment method', function (string $method, string $purpose) {
        // Act
        $paymentId = ($this->pay)(100, ['method' => $method, 'reference' => 'TX-1']);

        // Assert
        expect(($this->entry)('payment', $paymentId))->toHaveKey($purpose, '100.00');
    })->with([['bkash', 'wallet'], ['sslcommerz', 'wallet'], ['bank', 'bank'], ['other', 'other_money']]);

    it('has nothing of a payment that was taken back', function () {
        // Arrange
        $paymentId = ($this->pay)(1000);
        $allocationId = ($this->lastId)('payment_allocations');
        $publicId = DB::table('payments')->where('id', $paymentId)->value('public_id');

        // Act
        $this->putJson("{$this->world->url}/payments/{$publicId}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();

        // Assert
        expect(($this->entry)('payment', $paymentId))->toBe([])->and(($this->entry)('payment_allocation', $allocationId))->toBe([]);
    });

    it('has a refund, a credit note and a write-off', function () {
        // Arrange
        $publicId = DB::table('payments')->where('id', ($this->pay)(500, ['allocations' => []]))->value('public_id');
        $refundId = $this->postJson("{$this->world->url}/payments/{$publicId}/refunds", ['amount' => 200, 'reason' => 'Moves out'])->assertCreated()->json('data.refunds.0.id')
            ?? ($this->lastId)('refunds');
        foreach ([['status' => 'approved'], ['status' => 'completed', 'method' => 'cash', 'given_on' => $this->today]] as $step) {
            $this->putJson("{$this->world->url}/refunds/{$refundId}/status", $step)->assertOk();
        }
        $noteId = TestRecords::creditNote($this->invoice->id, ['amount' => 33.33]);
        DB::table('credit_notes')->where('id', $noteId)->update(['status' => 'approved']);

        // Act
        $this->putJson("{$this->world->url}/invoices/{$this->invoice->public_id}/status", ['status' => 'written_off', 'reason' => 'Gone'])->assertOk();

        // Assert
        expect(($this->entry)('refund', $refundId))->toBe(['advances' => '200.00', 'cash' => '-200.00'])
            ->and(($this->entry)('credit_note', $noteId))->toBe(['credits_given' => '33.33', 'receivable' => '-33.33'])
            ->and(($this->entry)('invoice_write_off', $this->invoice->id))->toBe(['written_off' => '900.00', 'receivable' => '-900.00']);
    });
});

describe('a journal', function () {
    it('is posted as its source is', function (string $role) {
        // Arrange
        $this->world->signIn($role, $this->world->vendorId);
        $paymentId = ($this->pay)(1000);

        // Act
        ($this->post)('invoice', $this->invoice->id);
        ($this->post)('payment', $paymentId);
        ($this->post)('payment_allocation', ($this->lastId)('payment_allocations'));

        // Assert
        $balances = DB::table('ledger_posted_lines as l')->join('financial_accounts as a', 'a.id', '=', 'l.account_id')
            ->groupBy('a.purpose')->orderBy('a.purpose')->selectRaw('a.purpose, sum(l.debit - l.credit) as balance')->pluck('balance', 'purpose')->all();
        expect($balances)->toBe(['advances' => '-66.67', 'cash' => '1000.00', 'gas_sales' => '-600.00', 'installation_income' => '-333.33', 'receivable' => '0.00']);
    })->with(['building.manager', 'organization.admin']);

    it('says nothing else', function (array $journal, ?Closure $line, string $message) {
        // Act & Assert
        expect(fn () => ($this->post)('invoice', $this->invoice->id, $journal, $line))->toThrow(QueryException::class, $message);
    })->with([
        'another amount' => [[], fn (object $row) => (object) [...(array) $row, 'debit' => $row->debit * 2, 'credit' => $row->credit * 2], 'are not what invoice'],
        'another account' => [[], fn (object $row) => (object) [...(array) $row, 'purpose' => $row->purpose === 'gas_sales' ? 'service_charges' : $row->purpose], 'are not what invoice'],
        'no customer' => [[], fn (object $row) => (object) [...(array) $row, 'customer_id' => null], 'are not what invoice'],
        'another day' => [['journal_date' => '2019-01-01'], null, 'is of organization'],
        'no building' => [['building_id' => null], null, 'is of organization'],
    ]);

    it('needs a source that stands', function (string $type) {
        // Act & Assert
        expect(fn () => ($this->post)($type, $this->invoice->id))->toThrow(QueryException::class, 'has nothing to post');
    })->with(['unknown' => ['bill'], 'not written off' => ['invoice_write_off']]);

    it('is posted once', function () {
        // Arrange
        ($this->post)('invoice', $this->invoice->id);

        // Act & Assert
        expect(fn () => ($this->post)('invoice', $this->invoice->id))->toThrow(QueryException::class, 'financial_journals_source_type_source_id_status_unique');
    });

    it('has a transaction of the same source', function (array $transaction) {
        // Act & Assert
        expect(fn () => ($this->post)('invoice', $this->invoice->id, transaction: $transaction))->toThrow(QueryException::class, 'is not what invoice');
    })->with(['another type' => [['transaction_type' => 'saas_subscription_paid']], 'no customer' => [['customer_id' => null]]]);

    it('has a number of its own organization', function () {
        // Arrange
        TestRecords::journal($this->world->vendorId, ['journal_no' => 'J-1']);
        $this->world->signIn('organization.admin', $this->world->ownerId);
        $this->getJson($this->world->url);

        // Act & Assert
        expect(TestRecords::journal($this->world->ownerId, ['journal_no' => 'J-1']))->toBeInt();
    });
});

describe('a reversal', function () {
    beforeEach(function () {
        $this->paymentId = ($this->pay)(1000, ['allocations' => []]);
        $this->journalId = ($this->post)('payment', $this->paymentId);
        $this->takeBack = fn () => $this->putJson("{$this->world->url}/payments/".DB::table('payments')->where('id', $this->paymentId)->value('public_id').'/status', ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();
        $this->reverse = function (array $journal = [], array $line = []): int {
            $id = TestRecords::journal($this->world->vendorId, ['building_id' => $this->world->buildingId, 'source_type' => 'journal_reversal', 'source_id' => $this->journalId,
                'reversal_of_journal_id' => $this->journalId, 'journal_date' => $this->today, ...$journal]);
            foreach (DB::table('financial_journal_lines')->where('journal_id', $this->journalId)->get() as $row) {
                TestRecords::journalLine($id, $row->account_id, $row->credit - $row->debit, ['building_id' => $row->building_id, 'customer_id' => $row->customer_id, ...$line]);
            }
            DB::table('financial_journals')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now()]);
            $original = DB::table('financial_transactions')->where('journal_id', $this->journalId)->first();
            TestRecords::financialTransaction($id, ['transaction_type' => 'reversal', 'reversal_of_transaction_id' => $original->id, 'customer_id' => $original->customer_id, 'payment_id' => $original->payment_id]);
            DB::statement('SET CONSTRAINTS ct_journal_balance_on_header, ct_journal_balance_on_lines, ct_posted_journal_requires_transaction, ct_reversal_mirrors_original IMMEDIATE');

            return $id;
        };
    });

    it('is posted once the payment is taken back', function () {
        // Arrange
        ($this->takeBack)();

        // Act
        ($this->reverse)();

        // Assert
        expect(DB::table('ledger_posted_lines')->groupBy('account_id')->selectRaw('sum(debit - credit) as balance')->pluck('balance')->unique()->all())->toBe(['0.00']);
    });

    it('is refused while the payment stands', function () {
        // Act & Assert
        expect($this->reverse)->toThrow(QueryException::class, 'is not reversed while its payment');
    });

    it('is of today and of the same customer', function (array $journal, array $line, string $message) {
        // Arrange
        ($this->takeBack)();

        // Act & Assert
        expect(fn () => ($this->reverse)($journal, $line))->toThrow(QueryException::class, $message);
    })->with(['another day' => [['journal_date' => '2026-06-01'], [], 'in its building and currency, on'], 'no customer' => [[], ['customer_id' => null], 'does not mirror journal']]);
});

describe('the accounts', function () {
    it('are the ready-made ones, opened once', function () {
        // Act
        DB::select('select open_ledger_accounts(?)', [$this->world->vendorId]);
        DB::select('select open_ledger_accounts(?)', [$this->world->vendorId]);

        // Assert
        expect(DB::table('financial_accounts')->orderBy('code')->pluck('purpose')->all())->toBe(array_column(DB::select('select purpose from ledger_chart() order by code'), 'purpose'))
            ->toHaveCount(11);
    });

    it('are not opened by hand', function (array $account) {
        // Act & Assert
        expect(fn () => TestRecords::financialAccount($this->world->vendorId, $account))->toThrow(QueryException::class, 'is not one of the ready-made accounts');
    })->with([
        'no purpose' => [['code' => '1000']],
        'another type' => [['purpose' => 'cash', 'code' => '1000', 'account_type' => 'expense']],
        'another number' => [['purpose' => 'cash', 'code' => '9999']],
    ]);
});

describe('a closed month', function () {
    it('takes no entry: that goes on the first open day', function () {
        // Arrange
        $month = now('Asia/Dhaka')->startOfMonth()->subMonthNoOverflow();
        $day = $month->addDays(9)->toDateString();
        ($this->close)($month->toDateString());
        $paymentId = ($this->pay)(50, ['received_on' => $day]);
        $refused = rescue(fn () => DB::transaction(fn () => ($this->post)('payment', $paymentId, ['journal_date' => $day])), fn (Throwable $e) => $e->getMessage(), report: false);

        // Act
        $journalId = ($this->post)('payment', $paymentId);

        // Assert
        expect($refused)->toContain('in a month that is closed')
            ->and(DB::table('financial_journals')->where('id', $journalId)->value('journal_date'))->toBe($month->addMonthNoOverflow()->toDateString());
    });

    it('is the next one, over already', function (string $month, string $message) {
        // Arrange
        ($this->close)('2026-03-01');

        // Act & Assert
        expect(fn () => ($this->close)($month))->toThrow(QueryException::class, $message);
    })->with([
        'a month between' => ['2026-05-01', 'The next month to close is 2026-04, not 2026-05'],
        'closed already' => ['2026-03-01', 'The next month to close is 2026-04, not 2026-03'],
        'not over' => ['2099-01-01', 'Month 2099-01 is not over yet'],
        'not a month' => ['2026-04-02', 'The next month to close is'],
    ]);

    it('is closed by an admin of the organization alone', function (string $role, bool $own, string $message) {
        // Arrange
        $this->world->signIn($role, $own ? $this->world->vendorId : $this->world->ownerId);
        $this->getJson($this->world->url);

        // Act & Assert
        expect(fn () => ($this->close)('2026-03-01'))->toThrow(QueryException::class, $message);
    })->with([
        'the manager' => ['building.manager', true, 'needs permission ledger.close'],
        'another organization' => ['organization.admin', false, 'row-level security'],
    ]);

    it('is not opened again', function (array $change) {
        // Arrange
        ($this->close)('2026-03-01');

        // Act & Assert
        expect(fn () => DB::table('ledger_closings')->update($change))->toThrow(QueryException::class);
    })->with(['hidden' => [['is_deleted' => true, 'deleted_at' => '2026-05-01', 'is_active' => false]], 'moved' => [['month' => '2026-02-01']]]);
});
