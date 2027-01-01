<?php

/**
 * Phase 9A (design V7.71): who writes and reads the money a vendor received,
 * and what a received payment says (doc/plan/probe-9.php).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

/** Cash of 300 the vendor received, unless told otherwise. */
function received(array $with = []): int
{
    return TestRecords::payment(test()->world->buildingId, ['customer_id' => test()->customerId, 'payee_organization_id' => test()->world->vendorId,
        'billing_mode' => 'authorized_meter_billing', 'status' => 'succeeded', 'amount' => 300, ...$with]);
}

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->customerId = TestRecords::customer($this->world->ownerId);
});

describe('who records a payment', function () {
    it('is the admin or the building manager of its vendor', function (string $role) {
        // Arrange
        $userId = $this->world->writeAs($role, $this->world->vendorId);

        // Act
        $id = received();

        // Assert
        expect(DB::table('payments')->where('id', $id)->value('received_by'))->toBe($userId);
    })->with(['organization.admin', 'building.manager']);

    it('is nobody else of the vendor', function (?string $role) {
        // Arrange
        $this->world->writeAs($role, $this->world->vendorId);

        // Act
        $write = fn () => received();

        // Assert
        expect($write)->toThrow(QueryException::class, 'needs permission payment.record');
    })->with(['no role' => null, 'vendor staff' => 'organization.vendor_staff']);

    it('is not the admin of the building\'s organization', function () {
        // Arrange
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act
        $write = fn () => received();

        // Assert
        expect($write)->toThrow(QueryException::class, 'row-level security');
    });

    it('needs billing in the plan', function () {
        // Arrange
        $this->world = new BillingWorld(features: ['module.gas_supply']);
        $this->customerId = TestRecords::customer($this->world->ownerId);
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        $write = fn () => received();

        // Assert
        expect($write)->toThrow(QueryException::class, 'module.billing');
    });

    it('cannot name somebody else as the receiver', function () {
        // Arrange
        $otherId = TestRecords::user();
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        $write = fn () => received(['received_by' => $otherId]);

        // Assert
        expect($write)->toThrow(QueryException::class, 'received_by');
    });
});

describe('who sees a payment', function () {
    it('is its vendor and the building\'s organization, not another vendor with access', function (string $organization, int $seen) {
        // Arrange
        received();
        $nextId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $nextId, ['access_role' => 'gas_vendor']);
        $this->world->writeAs(null, ['vendor' => $this->world->vendorId, 'owner' => $this->world->ownerId, 'next' => $nextId][$organization]);

        // Act
        $payments = DB::table('payments')->count();

        // Assert
        expect($payments)->toBe($seen);
    })->with([['vendor', 1], ['owner', 1], ['next', 0]]);

    it('sees its refunds too, but the building\'s organization writes none', function () {
        // Arrange
        $paymentId = received();
        TestRecords::refund($paymentId, ['amount' => 100]);
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act
        $seen = DB::table('refunds')->count();
        $write = fn () => DB::table('refunds')->insert(['payment_id' => $paymentId, 'refund_no' => 'RF-1', 'amount' => 50, 'reason' => 'Paid twice']);

        // Assert
        expect($seen)->toBe(1)->and($write)->toThrow(QueryException::class, 'row-level security');
    });
});

describe('a refund', function () {
    it('is asked for only with payment.record', function () {
        // Arrange
        $paymentId = received();
        $this->world->writeAs(null, $this->world->vendorId);

        // Act
        $write = fn () => DB::table('refunds')->insert(['payment_id' => $paymentId, 'refund_no' => 'RF-1', 'amount' => 50, 'reason' => 'Paid twice']);

        // Assert
        expect($write)->toThrow(QueryException::class, 'needs permission payment.record');
    });
});

describe('a received payment', function () {
    it('needs the reference of a bank or wallet', function (string $method) {
        // Act
        $write = fn () => received(['method' => $method]);

        // Assert
        expect($write)->toThrow(QueryException::class, "by {$method} needs the reference");
    })->with(['bkash', 'nagad', 'bank']);

    it('needs none for cash, nor while it is awaited', function (array $payment) {
        // Act
        $id = received($payment);

        // Assert
        expect(DB::table('payments')->where('id', $id)->value('reference'))->toBeNull();
    })->with(['cash' => [['method' => 'cash']], 'awaited' => [['method' => 'bkash', 'status' => 'pending']]]);

    it('counts one reference once', function (array $first, array $second) {
        // Arrange
        received(['method' => 'bkash', 'reference' => 'TX9ABC', ...$first]);

        // Act
        $write = fn () => received(['method' => 'bkash', 'reference' => 'TX9ABC', ...$second]);

        // Assert
        expect($write)->toThrow(QueryException::class, 'uq_payment_reference');
    })->with(['the same' => [[], []], 'in small letters' => [[], ['reference' => ' tx9abc']]]);

    it('may use a reference again', function (bool $reversed, array $second) {
        // Arrange
        $firstId = received(['method' => 'bkash', 'reference' => 'TX9ABC']);
        if ($reversed) {
            DB::table('payments')->where('id', $firstId)->update(['status' => 'reversed']);
        }

        // Act
        $id = received(['method' => 'bkash', 'reference' => 'TX9ABC', ...$second]);

        // Assert
        expect($id)->toBeGreaterThan($firstId);
    })->with(['after the first was reversed' => [true, []], 'by another method' => [false, ['method' => 'nagad']]]);

    it('keeps its reference', function () {
        // Arrange
        $id = received(['method' => 'bkash', 'reference' => 'TX9ABC']);

        // Act
        $change = fn () => DB::table('payments')->where('id', $id)->update(['reference' => 'TX9XYZ']);

        // Assert
        expect($change)->toThrow(QueryException::class, 'reference can no longer change');
    });

    it('is not of a day to come, nor from before the vendor supplied the building', function (Closure $day, string $message) {
        // Act
        $write = fn () => received(['received_at' => $day()]);

        // Assert
        expect($write)->toThrow(QueryException::class, $message);
    })->with(['tomorrow' => [fn () => now()->addDay(), 'in the future'], 'the day before' => [fn () => '2025-12-31 12:00:00+06', 'before its vendor supplied']]);

    it('may be of the vendor\'s first day', function () {
        // Act
        $id = received(['received_at' => '2026-01-01 00:30:00+06']);

        // Assert
        expect($id)->toBeInt();
    });

    it('has a number of its own vendor only', function () {
        // Arrange: another vendor, whose payments this one cannot see
        received(['payment_no' => 'PAY-1']);
        $this->world = new BillingWorld;
        $this->customerId = TestRecords::customer($this->world->ownerId);

        // Act
        $id = received(['payment_no' => 'PAY-1']);

        // Assert
        expect($id)->toBeInt();
    });
});

describe('a payment on a bill', function () {
    beforeEach(function () {
        $this->invoiceId = TestRecords::issuedInvoice();
        $this->paymentId = TestRecords::receivedPayment($this->invoiceId);
    });

    it('can be put on it again after it was taken off', function () {
        // Arrange
        $firstId = TestRecords::paymentAllocation($this->invoiceId, $this->paymentId, ['amount' => 1000]);
        DB::table('payment_allocations')->where('id', $firstId)->update(['status' => 'reversed']);

        // Act
        TestRecords::paymentAllocation($this->invoiceId, $this->paymentId, ['amount' => 2000]);

        // Assert
        expect(DB::scalar('select paid from invoice_balance(?)', [$this->invoiceId]))->toBe('2000.00');
    });

    it('leaves it due until the due date has passed', function () {
        // Act
        $move = fn () => DB::table('invoices')->where('id', $this->invoiceId)->update(['status' => 'overdue']);

        // Assert
        expect($move)->toThrow(QueryException::class, 'it is not overdue yet');
    });
});
