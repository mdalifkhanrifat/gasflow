<?php

/**
 * Money received from customers, put on their bills and taken back (Phase 9B,
 * V7.72). Each customer's bill is 3000 BDT: 100 m3 at 30.
 */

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
    $this->march = ($this->bill)(3, ['customer_id' => $this->customerId]);
    $this->today = now('Asia/Dhaka')->toDateString();
    $this->signIn = fn (string $role = 'building.manager', bool $rowLevelSecurity = true) => $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);
    $this->pay = fn (array $with = []): TestResponse => $this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => 4000, 'method' => 'cash', 'received_on' => $this->today, ...$with,
    ]);
    $this->reverse = fn (string $id, ?string $reason = 'Entered for another flat'): TestResponse => $this->putJson("{$this->world->url}/payments/{$id}/status", ['status' => 'reversed', 'reason' => $reason]);
    $publicIds = DB::table('invoices')->pluck('public_id', 'id');
    $this->publicId = fn (int $invoiceId): string => $publicIds[$invoiceId];
    $this->strangerId = TestRecords::customer($this->world->ownerId);
    $this->statuses = fn (): array => DB::table('invoices')->whereIn('id', [$this->february, $this->march])->orderBy('id')->pluck('status')->all();
});

dataset('payment layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('receiving money', function () {
    it('settles the oldest bill first', function (bool $rowLevelSecurity) {
        // Arrange
        $user = ($this->signIn)('building.manager', $rowLevelSecurity);

        // Act
        $response = ($this->pay)();

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'succeeded')->assertJsonPath('data.allocated', '4000.00')->assertJsonPath('data.unallocated', '0.00')
            ->assertJsonPath('data.allocations.*.invoice.invoice_no', ['V/B/202602/0001', 'V/B/202603/0001'])->assertJsonPath('data.allocations.*.amount', ['3000.00', '1000.00'])
            ->assertJsonPath('data.received_by.id', $user->public_id)->assertJsonPath('data.customer.name', 'Rahima Begum');
        expect(($this->statuses)())->toBe(['paid', 'partially_paid']);
    })->with('payment layers');

    it('keeps what is left as an advance', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $response = ($this->pay)(['amount' => '6500.50']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.allocated', '6000.00')->assertJsonPath('data.unallocated', '500.50');
    });

    it('settles the bills it is meant for', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $response = ($this->pay)(['amount' => 3000, 'allocations' => [['invoice' => ($this->publicId)($this->march), 'amount' => 3000]]]);

        // Assert
        $response->assertCreated();
        expect(($this->statuses)())->toBe(['issued', 'paid']);
    });

    it('is all an advance when no bill is named', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $response = ($this->pay)(['allocations' => []]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.unallocated', '4000.00')->assertJsonPath('data.allocations', []);
    });

    it('numbers payments one after the other', function () {
        // Arrange
        ($this->signIn)();
        $first = ($this->pay)(['amount' => 100])->json('data.payment_no');

        // Act
        $second = ($this->pay)(['amount' => 200])->json('data.payment_no');

        // Assert
        expect([substr($first, -5), substr($second, -5)])->toBe(['/0001', '/0002']);
    });

    it('takes the same amount on the same day again once that is confirmed', function () {
        // Arrange
        ($this->signIn)();
        ($this->pay)(['amount' => 100])->assertCreated();

        // Act
        $response = ($this->pay)(['amount' => 100, 'repeated' => true]);

        // Assert
        $response->assertCreated();
    });
});

describe('a payment is refused', function () {
    it('with the field that is wrong', function (string $field, Closure $with) {
        // Arrange
        ($this->signIn)();
        ($this->pay)(['amount' => 100, 'method' => 'bkash', 'reference' => 'TX1'])->assertCreated();

        // Act
        $response = ($this->pay)($with($this));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
        expect(DB::table('payments')->count())->toBe(1);
    })->with([
        'tomorrow' => ['received_on', fn ($test) => ['received_on' => now('Asia/Dhaka')->addDay()->toDateString()]],
        'before the vendor supplied the building' => ['received_on', fn () => ['received_on' => '2001-01-01']],
        'a wallet without a transaction number' => ['reference', fn () => ['method' => 'bkash']],
        'a transaction number used before' => ['reference', fn () => ['method' => 'bkash', 'reference' => 'tx1 ']],
        'the same amount on the same day' => ['repeated', fn () => ['amount' => 100]],
        'no amount' => ['amount', fn () => ['amount' => 0]],
        'an unknown method' => ['method', fn () => ['method' => 'shells']],
        'a customer never billed' => ['customer_id', fn ($test) => ['customer_id' => $test->strangerId]],
        'more on a bill than is due' => ['allocations.0.amount', fn ($test) => ['allocations' => [['invoice' => ($test->publicId)($test->march), 'amount' => 3000.01]]]],
        'more on bills than was received' => ['allocations', fn ($test) => ['amount' => 50, 'allocations' => [['invoice' => ($test->publicId)($test->march), 'amount' => 60]]]],
        'a bill of somebody else' => ['allocations.0.invoice', fn () => ['allocations' => [['invoice' => '01jgx0000000000000000000aa', 'amount' => 60]]]],
    ]);

    it('from the building\'s owner', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = ($this->pay)();

        // Assert
        $response->assertNotFound();
    })->with('payment layers');
});

describe('taking a payment back', function () {
    it('makes its bills due again', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('organization.admin', $rowLevelSecurity);
        $id = ($this->pay)()->json('data.id');

        // Act
        $response = ($this->reverse)($id);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'reversed')->assertJsonPath('data.allocated', '0.00')->assertJsonPath('data.unallocated', '0.00')
            ->assertJsonPath('data.allocations.*.status', ['reversed', 'reversed']);
        expect(($this->statuses)())->toBe(['issued', 'issued']);
    })->with('payment layers');

    it('leaves what another payment settled', function () {
        // Arrange
        ($this->signIn)('organization.admin');
        ($this->pay)(['amount' => 1000])->assertCreated();
        $id = ($this->pay)(['amount' => 2000])->json('data.id');

        // Act
        ($this->reverse)($id)->assertOk();

        // Assert
        expect(($this->statuses)())->toBe(['partially_paid', 'issued']);
    });

    it('is not for the manager', function () {
        // Arrange
        ($this->signIn)();
        $id = ($this->pay)()->json('data.id');

        // Act
        $response = ($this->reverse)($id);

        // Assert
        $response->assertForbidden();
    });

    it('needs a reason', function () {
        // Arrange
        ($this->signIn)('organization.admin');
        $id = ($this->pay)()->json('data.id');

        // Act
        $response = ($this->reverse)($id, null);

        // Assert
        $response->assertJsonValidationErrors('reason');
    });

    it('happens once', function () {
        // Arrange
        ($this->signIn)('organization.admin');
        $id = ($this->pay)()->json('data.id');
        ($this->reverse)($id)->assertOk();

        // Act
        $response = ($this->reverse)($id);

        // Assert
        $response->assertJsonValidationErrors('status');
    });
});

describe('the payments of a building', function () {
    it('are read by its owner, who may not record any', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('building.manager', $rowLevelSecurity);
        $id = ($this->pay)()->json('data.id');
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $list = $this->getJson("{$this->world->url}/payments");
        $one = $this->getJson("{$this->world->url}/payments/{$id}");

        // Assert
        $list->assertOk()->assertJsonPath('data.*.id', [$id])->assertJsonPath('meta.manages', false)->assertJsonPath('meta.decides', false);
        $one->assertOk()->assertJsonCount(2, 'data.allocations');
    })->with('payment layers');

    it('are found by transaction number', function () {
        // Arrange
        ($this->signIn)();
        ($this->pay)(['amount' => 100, 'method' => 'bkash', 'reference' => 'TX1'])->assertCreated();
        ($this->pay)(['amount' => 200, 'method' => 'bkash', 'reference' => 'TY2'])->assertCreated();

        // Act
        $response = $this->getJson("{$this->world->url}/payments?search=ty2");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.reference', ['TY2'])->assertJsonPath('meta.manages', true)->assertJsonPath('meta.decides', false);
    });
});

describe('a bill', function () {
    it('shows what was paid and what is still due', function () {
        // Arrange
        ($this->signIn)();
        ($this->pay)(['amount' => 1200])->assertCreated();

        // Act
        $response = $this->getJson("{$this->world->url}/invoices/".($this->publicId)($this->february));

        // Assert
        $response->assertOk()->assertJsonPath('data.paid', '1200.00')->assertJsonPath('data.due', '1800.00')->assertJsonPath('data.status', 'partially_paid')
            ->assertJsonPath('data.customer_id', $this->customerId);
    });

    it('is overdue once its due day has passed', function () {
        // Arrange
        ($this->signIn)();
        $this->travel(40)->days();

        // Act
        $response = $this->getJson("{$this->world->url}/invoices/".($this->publicId)($this->february));

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'overdue');
    });

    it('is never overdue once it is credited in full', function () {
        // Arrange
        $noteId = TestRecords::creditNote($this->february, ['amount' => 3000]);
        ($this->signIn)('organization.admin');
        $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved', 'reason' => 'Meter read twice'])->assertOk();
        $this->travel(40)->days();

        // Act
        $response = $this->getJson("{$this->world->url}/invoices?filter[status]=overdue");

        // Assert
        $response->assertOk()->assertJsonPath('data.*.invoice_no', ['V/B/202603/0001']);
    });

    it('is settled by a credit note for the rest', function () {
        // Arrange
        ($this->signIn)('organization.admin');
        ($this->pay)(['amount' => 2500])->assertCreated();
        $noteId = TestRecords::creditNote($this->february, ['amount' => 500]);

        // Act
        $response = $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved', 'reason' => 'Meter read twice']);

        // Assert
        $response->assertOk();
        expect(($this->statuses)())->toBe(['paid', 'issued']);
    });
});
