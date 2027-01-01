<?php

/**
 * Advances, refunds and write-offs (Phase 9D-1, V7.73). The February bill is
 * 3000 BDT: 100 m3 at 30.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $this->bill = function (int $month, array $with = []): int {
        $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, $month), ['billing_mode' => 'authorized_meter_billing']);

        return TestRecords::issuedInvoice($cycleId, [
            'billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId, 'invoice_no' => "V/B/20260{$month}/0001", ...$with,
        ]);
    };
    $this->february = ($this->bill)(2);
    $this->customerId = (int) DB::table('invoices')->where('id', $this->february)->value('customer_id');
    $this->invoice = "{$this->world->url}/invoices/".DB::table('invoices')->where('id', $this->february)->value('public_id');
    $this->today = now('Asia/Dhaka')->toDateString();
    $this->signIn = fn (string $role = 'organization.admin', bool $rowLevelSecurity = true) => $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);
    // A payment of the customer; gives its API path.
    $this->pay = fn (float $amount, array $with = []): string => "{$this->world->url}/payments/".$this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => $this->today, ...$with,
    ])->assertCreated()->json('data.id');
    $this->ask = fn (string $payment, float $amount = 500): TestResponse => $this->postJson("{$payment}/refunds", ['amount' => $amount, 'reason' => 'Moves out']);
    $this->move = fn (int $refundId, array $data): TestResponse => $this->putJson("{$this->world->url}/refunds/{$refundId}/status", $data);
    $this->give = fn (int $refundId, array $with = []): TestResponse => ($this->move)($refundId, ['status' => 'completed', 'method' => 'cash', 'given_on' => $this->today, ...$with]);
    $this->status = fn (int $invoiceId): string => DB::table('invoices')->where('id', $invoiceId)->value('status');
});

dataset('refund layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('an advance', function () {
    it('is put on the oldest bills by hand', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('building.manager', $rowLevelSecurity);
        $payment = ($this->pay)(3500, ['allocations' => []]);

        // Act
        $response = $this->postJson("{$payment}/allocations");

        // Assert
        $response->assertCreated()->assertJsonPath('data.allocated', '3000.00')->assertJsonPath('data.unallocated', '500.00');
        expect(($this->status)($this->february))->toBe('paid');
    })->with('refund layers');

    it('is not used when no bill is due', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(3500);

        // Act
        $response = $this->postJson("{$payment}/allocations");

        // Assert
        $response->assertJsonValidationErrors(['payment' => __('billing.advance_not_used')]);
    });

    it('is what a credit note leaves of a paid bill', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('organization.admin', $rowLevelSecurity);
        $payment = ($this->pay)(3000);
        $noteId = $this->postJson("{$this->invoice}/credit-notes", ['amount' => 700, 'reason' => 'Meter read twice'])->assertCreated()->json('data.id');

        // Act
        $response = $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved']);

        // Assert
        $response->assertOk();
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->getJson($payment)->assertJsonPath('data.allocated', '2300.00')->assertJsonPath('data.unallocated', '700.00');
        expect(($this->status)($this->february))->toBe('paid');
    })->with('refund layers');

    it('goes back on the same bill once the credit note is void', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(3000);
        $note = "{$this->world->url}/credit-notes/".$this->postJson("{$this->invoice}/credit-notes", ['amount' => 700, 'reason' => 'Meter read twice'])->json('data.id').'/status';
        $this->putJson($note, ['status' => 'approved'])->assertOk();
        $this->putJson($note, ['status' => 'void', 'reason' => 'It was right'])->assertOk();

        // Act
        $response = $this->postJson("{$payment}/allocations");

        // Assert
        $response->assertCreated()->assertJsonPath('data.allocated', '3000.00')->assertJsonPath('data.unallocated', '0.00');
        expect(($this->status)($this->february))->toBe('paid');
    });
});

describe('a refund', function () {
    it('is asked for by the manager and waits', function (bool $rowLevelSecurity) {
        // Arrange
        $user = ($this->signIn)('building.manager', $rowLevelSecurity);
        $payment = ($this->pay)(3500);

        // Act
        $response = ($this->ask)($payment);

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'requested')->assertJsonPath('data.amount', '500.00')->assertJsonPath('data.created_by.id', $user->public_id);
        $this->getJson($payment)->assertJsonPath('data.unallocated', '0.00')->assertJsonPath('data.refunds.0.refund_no', $response->json('data.refund_no'));
    })->with('refund layers');

    it('is given by the admin, who says how', function (bool $rowLevelSecurity) {
        // Arrange
        $user = ($this->signIn)('organization.admin', $rowLevelSecurity);
        $payment = ($this->pay)(3500);
        $id = ($this->ask)($payment)->json('data.id');
        ($this->move)($id, ['status' => 'approved'])->assertOk();

        // Act
        $response = ($this->give)($id, ['method' => 'bkash', 'reference' => 'TX9']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.method', 'bkash')->assertJsonPath('data.reference', 'TX9')
            ->assertJsonPath('data.approved_by.id', $user->public_id);
        $this->getJson($payment)->assertJsonPath('data.status', 'succeeded');
    })->with('refund layers');

    it('of the whole payment makes it refunded', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(500, ['allocations' => []]);
        $id = ($this->ask)($payment)->json('data.id');
        ($this->move)($id, ['status' => 'approved'])->assertOk();

        // Act
        ($this->give)($id)->assertOk();

        // Assert
        $this->getJson($payment)->assertJsonPath('data.status', 'refunded')->assertJsonPath('data.unallocated', '0.00');
    });

    it('that is rejected is an advance again', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(3500);
        $id = ($this->ask)($payment)->json('data.id');

        // Act
        ($this->move)($id, ['status' => 'rejected', 'reason' => 'Stays'])->assertOk();

        // Assert
        $this->getJson($payment)->assertJsonPath('data.unallocated', '500.00');
    });

    it('is never more than the advance', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(3500);

        // Act
        $response = ($this->ask)($payment, 500.01);

        // Assert
        $response->assertJsonValidationErrors(['amount' => __('billing.refund_above_advance', ['left' => '500.00'])]);
    });

    it('is not decided by the manager', function (string $status) {
        // Arrange
        ($this->signIn)('building.manager');
        $id = ($this->ask)(($this->pay)(3500))->json('data.id');

        // Act
        $response = ($this->move)($id, ['status' => $status, 'reason' => 'Moves out', 'method' => 'cash', 'given_on' => $this->today]);

        // Assert
        $response->assertForbidden();
    })->with(['approved', 'rejected', 'completed']);

    it('is given only as it should be', function (string $field, bool $approved, array $with) {
        // Arrange
        ($this->signIn)();
        $id = ($this->ask)(($this->pay)(3500))->json('data.id');
        if ($approved) {
            ($this->move)($id, ['status' => 'approved'])->assertOk();
        }

        // Act
        $response = ($this->give)($id, $with);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'before it is approved' => ['status', false, []],
        'by a wallet without its number' => ['reference', true, ['method' => 'bkash']],
        'on a day to come' => ['given_on', true, ['given_on' => '2099-01-01']],
        'before the money came' => ['given_on', true, ['given_on' => '2020-01-01']],
    ]);

    it('keeps its payment from being taken back', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(3500);
        ($this->ask)($payment)->assertCreated();

        // Act
        $response = $this->putJson("{$payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice']);

        // Assert
        $response->assertJsonValidationErrors(['status' => __('billing.payment_has_refund')]);
    });

    it('is read by the building\'s owner, who asks for none', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('building.manager', $rowLevelSecurity);
        $payment = ($this->pay)(3500);
        $id = ($this->ask)($payment)->json('data.id');
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $list = $this->getJson("{$this->world->url}/refunds?filter[status]=requested");
        $ask = ($this->ask)($payment);

        // Assert
        $list->assertOk()->assertJsonPath('data.*.id', [$id])->assertJsonPath('data.0.payment.customer', 'Rahima Begum');
        $ask->assertNotFound();
    })->with('refund layers');
});

describe('the database', function () {
    it('wants the method of a refund', function () {
        // Arrange
        $refundId = TestRecords::refund();
        foreach (['approved', 'processing'] as $status) {
            DB::table('refunds')->where('id', $refundId)->update(['status' => $status]);
        }

        // Act & Assert
        expect(fn () => DB::table('refunds')->where('id', $refundId)->update(['status' => 'completed', 'processed_at' => now()]))
            ->toThrow(QueryException::class, 'is given by a payment method');
    });

    it('does not reverse a payment of which money was given back', function () {
        // Arrange
        $paymentId = TestRecords::payment(overrides: ['status' => 'succeeded', 'received_at' => now()]);
        TestRecords::completeRefund($paymentId, 10);

        // Act & Assert
        expect(fn () => DB::table('payments')->where('id', $paymentId)->update(['status' => 'reversed']))->toThrow(QueryException::class, 'refunds');
    });
});

describe('a write-off', function () {
    it('gives up what is due and keeps what was paid', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('organization.admin', $rowLevelSecurity);
        ($this->pay)(1000);

        // Act
        $response = $this->putJson("{$this->invoice}/status", ['status' => 'written_off', 'reason' => 'Left the country']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'written_off');
        $this->getJson($this->invoice)->assertJsonPath('data.paid', '1000.00')->assertJsonPath('data.due', '0.00')->assertJsonPath('data.written_off', '2000.00');
    })->with('refund layers');

    it('is not for the manager', function () {
        // Arrange
        ($this->signIn)('building.manager');

        // Act
        $response = $this->putJson("{$this->invoice}/status", ['status' => 'written_off', 'reason' => 'Left the country']);

        // Assert
        $response->assertForbidden();
    });

    it('needs a reason', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $response = $this->putJson("{$this->invoice}/status", ['status' => 'written_off']);

        // Assert
        $response->assertJsonValidationErrors('reason');
    });

    it('keeps the payments on it from being taken back', function () {
        // Arrange
        ($this->signIn)();
        $payment = ($this->pay)(1000);
        $this->putJson("{$this->invoice}/status", ['status' => 'written_off', 'reason' => 'Left the country'])->assertOk();

        // Act
        $response = $this->putJson("{$payment}/status", ['status' => 'reversed', 'reason' => 'Entered twice']);

        // Assert
        $response->assertJsonValidationErrors(['status' => __('billing.bill_written_off')]);
    });
});

it('shows refunds and write-offs in the customer\'s account', function () {
    // Arrange
    ($this->signIn)();
    $payment = ($this->pay)(1500, ['allocations' => []]);
    $id = ($this->ask)($payment)->json('data.id');
    ($this->move)($id, ['status' => 'approved'])->assertOk();
    ($this->give)($id)->assertOk();
    $this->postJson("{$payment}/allocations")->assertCreated();
    $this->putJson("{$this->invoice}/status", ['status' => 'written_off', 'reason' => 'Left the country'])->assertOk();

    // Act
    $response = $this->getJson("{$this->world->url}/customers/{$this->customerId}/account");

    // Assert
    $response->assertOk()->assertJsonPath('data.refunded', '500.00')->assertJsonPath('data.written_off', '2000.00')->assertJsonPath('data.balance', '0.00');
});
