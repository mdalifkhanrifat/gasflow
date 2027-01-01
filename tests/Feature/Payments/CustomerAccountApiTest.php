<?php

/**
 * The account of a customer in a building (Phase 9C): bills of 3000 BDT,
 * credit notes and payments with the balance after each.
 */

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
    $this->strangerId = TestRecords::customer($this->world->ownerId);
    $this->account = fn (?int $customerId = null) => $this->getJson("{$this->world->url}/customers/".($customerId ?? $this->customerId).'/account');
    $this->pay = fn (float $amount) => $this->postJson("{$this->world->url}/payments", [
        'customer_id' => $this->customerId, 'amount' => $amount, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString(),
    ])->assertCreated()->json('data.id');
});

dataset('account layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

it('has the balance after each bill and payment, the newest first', function (bool $rowLevelSecurity) {
    // Arrange
    $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);
    ($this->pay)(1200);

    // Act
    $response = ($this->account)();

    // Assert
    $response->assertOk()->assertJsonPath('data.entries.*.kind', ['payment', 'invoice'])->assertJsonPath('data.entries.*.balance', ['1800.00', '3000.00'])
        ->assertJsonPath('data.billed', '3000.00')->assertJsonPath('data.paid', '1200.00')->assertJsonPath('data.balance', '1800.00')
        ->assertJsonPath('data.customer.name', 'Rahima Begum')->assertJsonPath('meta.manages', true);
})->with('account layers');

it('is below zero with an advance', function () {
    // Arrange
    $this->world->signIn('building.manager', $this->world->vendorId);
    ($this->pay)(3500.50);

    // Act
    $response = ($this->account)();

    // Assert
    $response->assertOk()->assertJsonPath('data.balance', '-500.50');
});

it('counts an approved credit note', function () {
    // Arrange
    $noteId = TestRecords::creditNote($this->invoiceId, ['amount' => 200]);
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved'])->assertOk();

    // Act
    $response = ($this->account)();

    // Assert
    $response->assertOk()->assertJsonPath('data.credited', '200.00')->assertJsonPath('data.balance', '2800.00');
});

it('leaves out a payment taken back', function () {
    // Arrange
    $this->world->signIn('organization.admin', $this->world->vendorId);
    $id = ($this->pay)(1200);
    $this->putJson("{$this->world->url}/payments/{$id}/status", ['status' => 'reversed', 'reason' => 'Entered twice'])->assertOk();

    // Act
    $response = ($this->account)();

    // Assert
    $response->assertOk()->assertJsonPath('data.entries.*.kind', ['invoice'])->assertJsonPath('data.balance', '3000.00');
});

it('is read by the building\'s owner, who records nothing', function (bool $rowLevelSecurity) {
    // Arrange
    $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

    // Act
    $response = ($this->account)();

    // Assert
    $response->assertOk()->assertJsonPath('data.balance', '3000.00')->assertJsonPath('meta.manages', false);
})->with('account layers');

it('is not there for a customer never billed in the building', function () {
    // Arrange
    $this->world->signIn('building.manager', $this->world->vendorId);

    // Act
    $response = ($this->account)($this->strangerId);

    // Assert
    $response->assertNotFound();
});
