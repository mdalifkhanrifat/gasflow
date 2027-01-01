<?php

/**
 * Installments paid without a bill (Phase 9D-2, V7.74). The agreement is 1000
 * BDT in four parts of 250, due on the 10th of February to May 2026; the
 * customer left at the end of March, so no bill takes the last two.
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
    // An agreement of who lives in a new flat until then (null: still does); gives its id.
    $this->agreement = function (string $code, ?string $until): int {
        $flat = $this->world->flat($code, '2026-02-01', $until);
        $agreementId = TestRecords::installationAgreement($this->world->buildingId, [
            'flat_id' => $flat['flat'], 'customer_id' => DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id'),
            'agreement_no' => "IA-{$code}", 'principal_amount' => 1000, 'installment_count' => 4, 'start_date' => '2026-02-10',
        ]);
        DB::insert('insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
            select a.id, a.building_id, s.* from installation_agreements a, installation_schedule(a.principal_amount, a.installment_count, a.start_date) s where a.id = ?', [$agreementId]);
        DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']);

        return $agreementId;
    };
    $this->left = ($this->agreement)('A-1', '2026-03-31');
    $this->customerId = (int) DB::table('installation_agreements')->where('id', $this->left)->value('customer_id');
    $this->signIn = fn (string $role = 'organization.admin', bool $rowLevelSecurity = true) => $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);
    $this->pay = fn (float $amount, array $with = []): TestResponse => $this->postJson("{$this->world->url}/payments", [
        'agreement_id' => $this->left, 'amount' => $amount, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString(), ...$with,
    ]);
    $this->parts = fn (?int $agreementId = null): array => DB::table('installation_installments')->where('installation_agreement_id', $agreementId ?? $this->left)->orderBy('installment_no')
        ->get()->map(fn (object $part): string => "{$part->status} {$part->paid_amount}")->all();
    $this->atCommit = fn () => DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
});

dataset('installment layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('money for an agreement', function () {
    it('settles what no bill takes, the earliest first', function (bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)('building.manager', $rowLevelSecurity);

        // Act
        $response = ($this->pay)(300);

        // Assert
        ($this->atCommit)();
        $response->assertCreated()->assertJsonPath('data.customer.id', $this->customerId)->assertJsonPath('data.unallocated', '0.00')
            ->assertJsonPath('data.allocations.*.amount', ['250.00', '50.00'])->assertJsonPath('data.allocations.0.invoice', null)
            ->assertJsonPath('data.allocations.*.installment.no', [3, 4])->assertJsonPath('data.allocations.0.installment.agreement_no', 'IA-A-1');
        expect(($this->parts)())->toBe(['scheduled 0.00', 'scheduled 0.00', 'paid 250.00', 'partially_paid 50.00']);
    })->with('installment layers');

    it('completes a part that was paid in part', function () {
        // Arrange
        ($this->signIn)('building.manager');
        ($this->pay)(300)->assertCreated();

        // Act
        $response = ($this->pay)(200);

        // Assert
        ($this->atCommit)();
        $response->assertCreated();
        expect(($this->parts)()[3])->toBe('paid 250.00');
    });

    it('goes to an earlier vendor', function () {
        // Arrange
        $agreementId = ($this->agreement)('A-2', null);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-04-30', 'status' => 'ended']);
        ($this->signIn)('building.manager');

        // Act
        $response = ($this->pay)(250, ['agreement_id' => $agreementId]);

        // Assert
        ($this->atCommit)();
        $response->assertCreated();
        expect(($this->parts)($agreementId))->toBe(['scheduled 0.00', 'scheduled 0.00', 'scheduled 0.00', 'paid 250.00']);
    });

    it('is not more than what is left', function () {
        // Arrange
        ($this->signIn)('building.manager');

        // Act
        $response = ($this->pay)(500.01);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => __('billing.payment_above_installments', ['due' => '500.00'])]);
    });

    it('is refused while the bills take its parts', function () {
        // Arrange
        $agreementId = ($this->agreement)('A-2', null);
        ($this->signIn)('building.manager');

        // Act
        $response = ($this->pay)(250, ['agreement_id' => $agreementId]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['agreement_id' => __('billing.nothing_owed_directly')]);
    });

    it('is asked about when it looks recorded already', function () {
        // Arrange
        ($this->signIn)('building.manager');
        ($this->pay)(100)->assertCreated();

        // Act
        $response = ($this->pay)(100);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('repeated');
    });

    it('names no customer or bills of its own', function (array $with) {
        // Arrange
        ($this->signIn)('building.manager');

        // Act
        $response = ($this->pay)(100, $with);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('agreement_id');
    })->with(['a customer' => [['customer_id' => 1]], 'bills' => [['allocations' => [['invoice' => 'x', 'amount' => 1]]]]]);

    it('is not for the agreement of another vendor', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = ($this->pay)(100);

        // Assert
        $response->assertNotFound();
    });
});

it('is owed again when the payment is taken back', function () {
    // Arrange
    ($this->signIn)();
    $id = ($this->pay)(300)->json('data.id');

    // Act
    $response = $this->putJson("{$this->world->url}/payments/{$id}/status", ['status' => 'reversed', 'reason' => 'Entered twice']);

    // Assert
    ($this->atCommit)();
    $response->assertOk();
    expect(($this->parts)())->toBe(array_fill(0, 4, 'scheduled 0.00'));
});

it('keeps an agreement with a part paid in part from being cancelled', function () {
    // Arrange
    ($this->signIn)();
    ($this->pay)(300)->assertCreated();

    // Act
    $response = $this->putJson("{$this->world->url}/installation-agreements/{$this->left}/status", ['status' => 'cancelled', 'reason' => 'Gone']);

    // Assert
    $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.installment_partly_paid')]);
});

it('is shown on the agreement with what is paid without a bill', function () {
    // Arrange
    ($this->signIn)('building.manager');
    ($this->pay)(300)->assertCreated();

    // Act
    $response = $this->getJson("{$this->world->url}/installation-agreements/{$this->left}");

    // Assert
    $response->assertOk()->assertJsonPath('data.installments.*.owed_directly', [false, false, false, true])->assertJsonPath('data.installments.3.paid', '50.00')
        ->assertJsonPath('data.direct_amount', '300.00')->assertJsonPath('data.scheduled_amount', '700.00')->assertJsonPath('data.billed_amount', '0.00')
        ->assertJsonPath('meta.receives', true);
});

it('leaves the balance of a customer without bills at nothing', function () {
    // Arrange
    ($this->signIn)('building.manager');
    ($this->pay)(300)->assertCreated();

    // Act
    $response = $this->getJson("{$this->world->url}/customers/{$this->customerId}/account");

    // Assert
    $response->assertOk()->assertJsonPath('data.balance', '0.00')->assertJsonPath('data.installments', '300.00')->assertJsonPath('data.paid', '300.00')
        ->assertJsonPath('data.customer.name', 'Occupant of A-1');
    expect($response->json('data.entries.*.no'))->toContain('IA-A-1/3', 'IA-A-1/4');
});

describe('the database', function () {
    beforeEach(function () {
        $this->payment = TestRecords::payment($this->world->buildingId, [
            'customer_id' => $this->customerId, 'payee_organization_id' => $this->world->vendorId, 'billing_mode' => 'authorized_meter_billing', 'amount' => 500, 'status' => 'succeeded',
        ]);
        $this->part = fn (int $no): int => (int) DB::table('installation_installments')->where('installation_agreement_id', $this->left)->where('installment_no', $no)->value('id');
        $this->allocate = fn (int $no, array $with = []) => DB::table('payment_allocations')->insert([
            'payment_id' => $this->payment, 'installation_installment_id' => ($this->part)($no), 'building_id' => $this->world->buildingId,
            'customer_id' => $this->customerId, 'billing_mode' => 'authorized_meter_billing', 'amount' => 250, ...$with,
        ]);
    });

    it('refuses money on a part that a bill takes', function () {
        // Act & Assert
        expect(fn () => ($this->allocate)(2))->toThrow(QueryException::class, 'Installment 2 of agreement IA-A-1 is not owed directly');
    });

    it('needs one target for an allocation', function () {
        // Act & Assert
        expect(fn () => ($this->allocate)(3, ['installation_installment_id' => null]))->toThrow(QueryException::class, 'ck_payment_allocations_target');
    });

    it('refuses money of another customer', function () {
        // Arrange
        $agreementId = ($this->agreement)('A-2', '2026-03-31');
        $part = DB::table('installation_installments')->where('installation_agreement_id', $agreementId)->where('installment_no', 3)->value('id');

        // Act & Assert
        expect(fn () => ($this->allocate)(3, ['installation_installment_id' => $part]))->toThrow(QueryException::class, 'is not of the vendor, building, customer and currency');
    });

    it('refuses a part that says other than its payments do', function (bool $allocated, array $part, string $message) {
        // Arrange
        if ($allocated) {
            ($this->allocate)(3);
        }
        DB::table('installation_installments')->where('id', ($this->part)(3))->update($part);

        // Act & Assert
        expect($this->atCommit)->toThrow(QueryException::class, $message);
    })->with([
        'paid by nothing' => [false, ['status' => 'paid', 'paid_amount' => 250], 'says 250.00 is paid, the payments put 0 on it'],
        'less than it got' => [true, ['status' => 'partially_paid', 'paid_amount' => 100], 'says 100.00 is paid, the payments put 250.00 on it'],
    ]);
});
