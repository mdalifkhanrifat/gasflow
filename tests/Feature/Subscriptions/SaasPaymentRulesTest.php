<?php

/**
 * A SaaS payment pays an open invoice in its currency, never more than it
 * owes, and the invoice says what its payments say (owner decision D73-3,
 * design V7.37).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Moves a SaaS invoice to the status its payments give.
 */
function settleSaasInvoiceAs(int $invoiceId, string $status): void
{
    DB::table('saas_invoices')->where('id', $invoiceId)->update(['status' => $status]);
}

function moveSaasPayment(int $paymentId, string $status): void
{
    DB::table('saas_payments')->where('id', $paymentId)->update(['status' => $status]);
}

/**
 * Runs the checks deferred to COMMIT now (the test transaction never
 * commits), then defers them again.
 */
function checkSaasCommit(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
}

/**
 * Records a succeeded payment and moves its invoice as the payments say.
 */
function paySaasInvoice(int $invoiceId, string $amount, string $invoiceStatus): int
{
    $paymentId = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => $amount, 'status' => 'succeeded', 'paid_at' => now()]);
    settleSaasInvoiceAs($invoiceId, $invoiceStatus);

    return $paymentId;
}

describe('a SaaS payment', function () {
    it('moves along its state machine', function (string $to) {
        // Arrange
        $id = TestRecords::saasPayment();

        // Act
        moveSaasPayment($id, $to);

        // Assert
        expect(DB::table('saas_payments')->where('id', $id)->value('status'))->toBe($to);
    })->with(['succeeded', 'failed']);

    it('never comes back once decided', function (string $from, string $to) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        $id = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);
        moveSaasPayment($id, $from);

        // Act & Assert
        expect(fn () => moveSaasPayment($id, $to))->toThrow(QueryException::class, "Status transition {$from} -> {$to} is not allowed");
    })->with([['succeeded', 'pending'], ['failed', 'pending'], ['failed', 'succeeded'], ['succeeded', 'failed']]);

    it('takes a method of the catalogue', function () {
        // Arrange
        $row = ['method' => 'magic'];

        // Act & Assert
        expect(fn () => TestRecords::saasPayment($row))->toThrow(QueryException::class, 'fk_saas_payments_method');
    });

    it('is in the currency of its invoice', function () {
        // Arrange
        $row = ['currency' => 'USD'];

        // Act & Assert
        expect(fn () => TestRecords::saasPayment($row))->toThrow(QueryException::class, 'fk_saas_payments_invoice_currency');
    });

    it('pays only an open invoice', function (string $status) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice(['status' => $status]);

        // Act & Assert
        expect(fn () => TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]))
            ->toThrow(QueryException::class, "saas_invoices {$invoiceId} is {$status}");
    })->with(['draft', 'paid', 'void']);

    it('does not succeed on an invoice that was voided', function (Closure $write) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        $pendingId = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);
        settleSaasInvoiceAs($invoiceId, 'void');

        // Act & Assert
        expect(fn () => $write($invoiceId, $pendingId))->toThrow(QueryException::class, "saas_invoices {$invoiceId} is void");
    })->with([
        'a pending payment settled' => [fn (int $invoiceId, int $pendingId) => moveSaasPayment($pendingId, 'succeeded')],
        'a succeeded payment recorded' => [fn (int $invoiceId) => TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'status' => 'succeeded'])],
    ]);

    it('pays an invoice that is still owed', function (string $status) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice(['status' => $status]);

        // Act
        $id = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);

        // Assert
        expect(DB::table('saas_payments')->where('id', $id)->value('saas_invoice_id'))->toBe($invoiceId);
    })->with(['issued', 'partially_paid', 'overdue']);

    it('never pays more than the invoice owes', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice(['status' => 'partially_paid']);

        // Act & Assert
        expect(fn () => TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => '1000.01', 'status' => 'succeeded']))
            ->toThrow(QueryException::class, 'would be paid beyond its total: 1500.01 paid');
    });

    it('settles a pending payment only within what is owed', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        $first = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => 1000]);
        $second = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => 1000]);
        moveSaasPayment($first, 'succeeded');
        settleSaasInvoiceAs($invoiceId, 'partially_paid');

        // Act & Assert
        expect(fn () => moveSaasPayment($second, 'succeeded'))->toThrow(QueryException::class, 'would be paid beyond its total');
    });

    it('keeps what it says once decided', function (string $status, string $column, mixed $value) {
        // Arrange
        $id = TestRecords::saasPayment();
        moveSaasPayment($id, $status);

        // Act & Assert
        expect(fn () => DB::table('saas_payments')->where('id', $id)->update([$column => $value]))
            ->toThrow(QueryException::class, "{$column} can no longer change");
    })->with([
        ['succeeded', 'amount', 1],
        ['succeeded', 'method', 'cash'],
        ['succeeded', 'paid_at', '2026-01-01 00:00:00+06'],
        ['failed', 'provider_reference', 'TRX-LATE'],
        ['failed', 'saas_invoice_id', null],
    ]);

    it('is completed while it is pending', function () {
        // Arrange
        $id = TestRecords::saasPayment();

        // Act
        DB::table('saas_payments')->where('id', $id)->update(['provider_reference' => 'TRX-1', 'method' => 'nagad']);

        // Assert
        expect((array) DB::table('saas_payments')->where('id', $id)->first(['provider_reference', 'method']))
            ->toBe(['provider_reference' => 'TRX-1', 'method' => 'nagad']);
    });
});

describe('the balance of a SaaS invoice', function () {
    it('counts only succeeded payments', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => 100]);
        moveSaasPayment(TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => 200]), 'failed');
        paySaasInvoice($invoiceId, '400', 'partially_paid');
        moveSaasPayment(paySaasInvoice($invoiceId, '800', 'partially_paid'), 'refunded');
        DB::table('saas_invoices')->where('id', $invoiceId)->update(['status' => 'partially_paid']);

        // Act
        $balance = DB::selectOne('select * from saas_invoice_balance(?)', [$invoiceId]);

        // Assert
        expect([$balance->total, $balance->paid, $balance->due])->toBe(['1500.00', '400.00', '1100.00']);
    });
});

describe('the status of a SaaS invoice', function () {
    it('says what its payments say', function (string $amount, string $status) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => $amount, 'status' => 'succeeded']);

        // Act
        settleSaasInvoiceAs($invoiceId, $status);
        checkSaasCommit();

        // Assert
        expect(DB::table('saas_invoices')->where('id', $invoiceId)->value('status'))->toBe($status);
    })->with([['1500', 'paid'], ['500', 'partially_paid'], ['500', 'overdue']]);

    it('cannot say what its payments do not', function (string $from, ?string $amount, string $to) {
        // Arrange
        $invoiceId = TestRecords::saasInvoice(['status' => $from]);
        if ($amount !== null) {
            TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => $amount, 'status' => 'succeeded']);
        }

        // Act & Assert
        expect(fn () => settleSaasInvoiceAs($invoiceId, $to))->toThrow(QueryException::class, "cannot be {$to}");
    })->with([
        'paid with a third' => ['issued', '500', 'paid'],
        'paid with nothing' => ['issued', null, 'paid'],
        'partially paid with nothing' => ['issued', null, 'partially_paid'],
        'partially paid with all' => ['issued', '1500', 'partially_paid'],
        'overdue with all' => ['issued', '1500', 'overdue'],
        'void with something paid' => ['issued', '500', 'void'],
        'back to issued with something paid' => ['paid', null, 'issued'],
    ]);

    it('is moved in the same transaction as the payment', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => 1500, 'status' => 'succeeded']);

        // Act & Assert
        expect(fn () => checkSaasCommit())->toThrow(QueryException::class, "SaaS invoice {$invoiceId} cannot be issued");
    });

    it('shows its debt again after a refund', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        $paymentId = paySaasInvoice($invoiceId, '1500', 'paid');

        // Act
        moveSaasPayment($paymentId, 'refunded');
        settleSaasInvoiceAs($invoiceId, 'issued');
        checkSaasCommit();

        // Assert
        expect(DB::table('saas_invoices')->where('id', $invoiceId)->value('status'))->toBe('issued');
    });

    it('cannot stay paid after a refund', function () {
        // Arrange
        $invoiceId = TestRecords::saasInvoice();
        $paymentId = paySaasInvoice($invoiceId, '1500', 'paid');
        moveSaasPayment($paymentId, 'refunded');

        // Act & Assert
        expect(fn () => checkSaasCommit())->toThrow(QueryException::class, "SaaS invoice {$invoiceId} cannot be paid");
    });
});
