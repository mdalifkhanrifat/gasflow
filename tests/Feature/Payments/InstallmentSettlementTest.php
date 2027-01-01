<?php

/**
 * Installments follow the money of their bill (Phase 9B, V7.72): gas first,
 * installments last. The bill is 933.33 BDT: 20 m3 at 30 and a part of 333.33.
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
    $this->flat = $flat = $this->world->flat('A-1');
    $this->customerId = (int) DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id');
    $agreementId = TestRecords::installationAgreement($this->world->buildingId, [
        'flat_id' => $flat['flat'], 'customer_id' => $this->customerId, 'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-02-10',
    ]);
    DB::insert('insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
        select a.id, a.building_id, s.* from installation_agreements a, installation_schedule(a.principal_amount, a.installment_count, a.start_date) s where a.id = ?', [$agreementId]);
    DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']);
    $this->issue = function (int $periodId): void {
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
        foreach (['approved', 'issued'] as $status) {
            $this->putJson("{$cycle}/status", ['status' => $status, 'reason' => 'Checked'])->assertOk();
        }
    };
    ($this->issue)($this->world->february([[$flat, 20]]));
    $this->pay = fn (float $amount): TestResponse => $this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString(),
    ])->assertCreated();
    $this->part = fn (): array => array_values((array) DB::table('installation_installments')->where('installment_no', 1)->first(['status', 'paid_amount']));
});

it('is settled with what is left after the gas', function (float $paid, array $part) {
    // Act
    ($this->pay)($paid);

    // Assert
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect(($this->part)())->toBe($part);
})->with([
    'nothing left' => [600, ['invoiced', '0.00']],
    'something left' => [700, ['partially_paid', '100.00']],
    'all of it' => [933.33, ['paid', '333.33']],
]);

it('is due again when the payment is taken back', function () {
    // Arrange
    $id = ($this->pay)(933.33)->json('data.id');

    // Act
    $this->putJson("{$this->world->url}/payments/{$id}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();

    // Assert
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    expect(($this->part)())->toBe(['invoiced', '0.00']);
});

it('may not say other than its bill does', function () {
    // Arrange
    ($this->pay)(700);
    DB::table('installation_installments')->where('installment_no', 1)->update(['paid_amount' => 50]);

    // Act & Assert
    expect(fn () => DB::statement('SET CONSTRAINTS ALL IMMEDIATE'))->toThrow(QueryException::class, 'its bill 100.00');
});

it('settles the next month\'s bill from an advance when that is issued', function () {
    // Arrange: March is 300 BDT of gas and the second part of 333.33
    $id = ($this->pay)(1333.33)->json('data.id');

    // Act
    ($this->issue)($this->world->month(3, [[$this->flat, 30, 20]]));

    // Assert
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    $this->getJson("{$this->world->url}/payments/{$id}")->assertJsonPath('data.allocations.*.amount', ['933.33', '400.00'])->assertJsonPath('data.unallocated', '0.00');
    expect(DB::table('installation_installments')->where('installment_no', 2)->first(['status', 'paid_amount']))->toEqual((object) ['status' => 'partially_paid', 'paid_amount' => '100.00']);
});
