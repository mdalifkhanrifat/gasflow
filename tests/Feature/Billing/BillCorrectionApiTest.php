<?php

/**
 * Credit notes and disputes on issued invoices (Phase 8C-1, V7.64).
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
    $this->invoice = "{$this->world->url}/invoices/".DB::table('invoices')->where('id', $this->invoiceId)->value('public_id');
});

dataset('correction layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** @return array<string, mixed> */
function credit(float|string $amount = 200): array
{
    return ['amount' => $amount, 'reason' => 'Meter read twice'];
}

/** A credit note of the invoice, moved through the statuses. */
function creditIn(int $invoiceId, array $statuses, float $amount = 200): int
{
    $id = TestRecords::creditNote($invoiceId, ['amount' => $amount]);
    foreach ($statuses as $status) {
        DB::table('credit_notes')->where('id', $id)->update(['status' => $status]);
    }

    return $id;
}

describe('a credit note', function () {
    it('is written by the manager and waits for approval', function (bool $rowLevelSecurity) {
        // Arrange
        $user = $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = $this->postJson("{$this->invoice}/credit-notes", credit('200.50'));

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'pending_approval')->assertJsonPath('data.amount', '200.50')
            ->assertJsonPath('data.credit_note_no', 'V/B/202602/0001/C1')->assertJsonPath('data.created_by.id', $user->public_id)
            ->assertJsonPath('data.invoice.invoice_no', 'V/B/202602/0001');
    })->with('correction layers');

    it('lowers what is due once approved', function (bool $rowLevelSecurity) {
        // Arrange
        $id = creditIn($this->invoiceId, []);
        $user = $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = $this->putJson("{$this->world->url}/credit-notes/{$id}/status", ['status' => 'approved']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.approved_by.id', $user->public_id);
        $this->getJson($this->invoice)->assertJsonPath('data.total', '3000.00')->assertJsonPath('data.credited', '200.00')
            ->assertJsonPath('data.due', '2800.00')->assertJsonCount(1, 'data.credit_notes');
    })->with('correction layers');

    it('changes nothing while it waits', function () {
        // Arrange
        creditIn($this->invoiceId, []);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $response = $this->getJson($this->invoice);

        // Assert
        $response->assertJsonPath('data.credited', '0.00')->assertJsonPath('data.due', '3000.00');
    });

    it('may be approved by the admin who wrote it', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $id = $this->postJson("{$this->invoice}/credit-notes", credit())->json('data.id');

        // Act & Assert
        $this->putJson("{$this->world->url}/credit-notes/{$id}/status", ['status' => 'approved'])->assertOk();
    });

    it('is not decided by the manager', function (array $before, string $status) {
        // Arrange
        $id = creditIn($this->invoiceId, $before);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        $this->putJson("{$this->world->url}/credit-notes/{$id}/status", ['status' => $status, 'reason' => 'Checked'])->assertForbidden();
    })->with(['approved' => [[], 'approved'], 'rejected' => [[], 'rejected'], 'void' => [['approved'], 'void']]);

    it('needs a reason to be taken back', function (array $before, string $status) {
        // Arrange
        $id = creditIn($this->invoiceId, $before);
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $url = "{$this->world->url}/credit-notes/{$id}/status";

        // Act
        $without = $this->putJson($url, ['status' => $status]);
        $with = $this->putJson($url, ['status' => $status, 'reason' => 'Wrong bill']);

        // Assert
        $without->assertUnprocessable()->assertJsonValidationErrors(['reason' => __('billing.reason_needed')]);
        $with->assertOk()->assertJsonPath('data.status', $status);
    })->with(['rejected' => [[], 'rejected'], 'void' => [['approved'], 'void']]);

    it('is never more than what is due', function () {
        // Arrange
        creditIn($this->invoiceId, ['approved'], 2900);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->postJson("{$this->invoice}/credit-notes", credit(100.01));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => __('billing.credit_above_due', ['due' => '100.00'])]);
    });

    it('is not approved for more than is still due', function () {
        // Arrange
        $id = creditIn($this->invoiceId, [], 2000);
        creditIn($this->invoiceId, ['approved'], 1500);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $response = $this->putJson("{$this->world->url}/credit-notes/{$id}/status", ['status' => 'approved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.credit_above_due', ['due' => '1500.00'])]);
    });

    it('refuses a wrong amount or no reason', function (array $data, string $field) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act & Assert
        $this->postJson("{$this->invoice}/credit-notes", [...credit(), ...$data])->assertUnprocessable()->assertJsonValidationErrors([$field]);
    })->with([
        'zero' => [['amount' => 0], 'amount'], 'three decimals' => [['amount' => 1.005], 'amount'], 'no reason' => [['reason' => ''], 'reason'],
    ]);
});

describe('a dispute', function () {
    it('is written down by the manager', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = $this->postJson("{$this->invoice}/disputes", ['category' => 'reading', 'description' => 'My meter shows less']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'open')->assertJsonPath('data.dispute_no', 'V/B/202602/0001/D1')->assertJsonPath('data.category', 'reading');
    })->with('correction layers');

    it('is looked into and answered', function (string $status, bool $rowLevelSecurity) {
        // Arrange
        $id = TestRecords::billingDispute($this->invoiceId);
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);
        $url = "{$this->world->url}/billing-disputes/{$id}/status";
        $this->putJson($url, ['status' => 'investigating'])->assertOk()->assertJsonPath('data.status', 'investigating');

        // Act
        $response = $this->putJson($url, ['status' => $status, 'resolution' => 'The meter was read again']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', $status)->assertJsonPath('data.resolution', 'The meter was read again');
        expect($response->json('data.resolved_at'))->not->toBeNull();
    })->with(['resolved', 'rejected', 'closed'])->with('correction layers');

    it('needs an answer to end', function () {
        // Arrange
        $id = TestRecords::billingDispute($this->invoiceId);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->putJson("{$this->world->url}/billing-disputes/{$id}/status", ['status' => 'resolved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['resolution' => __('billing.answer_needed')]);
    });

    it('does not move once it ended', function () {
        // Arrange
        $id = TestRecords::billingDispute($this->invoiceId);
        DB::table('billing_disputes')->where('id', $id)->update(['status' => 'closed', 'resolution' => 'Withdrawn']);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->putJson("{$this->world->url}/billing-disputes/{$id}/status", ['status' => 'investigating']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.move_refused')]);
    });

    it('is open once at a time', function () {
        // Arrange
        TestRecords::billingDispute($this->invoiceId);
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->postJson("{$this->invoice}/disputes", ['category' => 'rate', 'description' => 'Too dear']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['category' => __('billing.dispute_open')]);
    });
});

describe('both', function () {
    it('are refused on an invoice that is not issued', function (string $path, array $data, string $field) {
        // Arrange
        DB::table('invoices')->where('id', $this->invoiceId)->update(['status' => 'issued']);
        $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 3), ['billing_mode' => 'authorized_meter_billing']);
        $draft = DB::table('invoices')->where('id', TestRecords::invoice($cycleId, [
            'billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId,
        ]))->value('public_id');
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $response = $this->postJson("{$this->world->url}/invoices/{$draft}/{$path}", $data);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors([$field => __('billing.not_issued')]);
    })->with([
        'credit note' => ['credit-notes', ['amount' => 1, 'reason' => 'Early'], 'amount'],
        'dispute' => ['disputes', ['category' => 'other', 'description' => 'Early'], 'category'],
    ]);

    it('are listed for who bills the building and for its owner, who only reads', function (string $organization, bool $manages, bool $rowLevelSecurity) {
        // Arrange
        creditIn($this->invoiceId, []);
        TestRecords::billingDispute($this->invoiceId);
        $this->world->signIn('organization.admin', $this->world->{$organization}, $rowLevelSecurity);

        // Act
        $responses = [$this->getJson("{$this->world->url}/credit-notes?filter[status]=pending_approval"), $this->getJson("{$this->world->url}/billing-disputes?filter[status]=open")];

        // Assert
        foreach ($responses as $response) {
            $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.manages', $manages)->assertJsonPath('data.0.invoice.invoice_no', 'V/B/202602/0001');
        }
    })->with(['the vendor' => ['vendorId', true], 'the owner' => ['ownerId', false]])->with('correction layers');

    it('are not written by who only reads the bills', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $noteId = creditIn($this->invoiceId, []);
        $disputeId = TestRecords::billingDispute($this->invoiceId);
        $this->world->signIn($role, $this->world->{$organization}, $rowLevelSecurity);

        // Act & Assert
        $this->postJson("{$this->invoice}/credit-notes", credit())->assertNotFound();
        $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved'])->assertNotFound();
        $this->postJson("{$this->invoice}/disputes", ['category' => 'rate', 'description' => 'Too dear'])->assertNotFound();
        $this->putJson("{$this->world->url}/billing-disputes/{$disputeId}/status", ['status' => 'investigating'])->assertNotFound();
    })->with(['the owner' => ['organization.admin', 'ownerId'], 'vendor staff' => ['organization.vendor_staff', 'vendorId']])->with('correction layers');

    it('are hidden from another vendor of the building', function (bool $rowLevelSecurity) {
        // Arrange
        $noteId = creditIn($this->invoiceId, []);
        TestRecords::billingDispute($this->invoiceId);
        $otherId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $otherId, ['access_role' => 'gas_vendor']);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-28', 'status' => 'ended']);
        TestRecords::vendorAssignment($this->world->buildingId, '2026-03-01', ['vendor_organization_id' => $otherId]);
        $this->world->signIn('organization.admin', $otherId, $rowLevelSecurity);

        // Act & Assert
        $this->getJson("{$this->world->url}/credit-notes")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("{$this->world->url}/billing-disputes")->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("{$this->invoice}/credit-notes", credit())->assertNotFound();
        $this->putJson("{$this->world->url}/credit-notes/{$noteId}/status", ['status' => 'approved'])->assertNotFound();
    })->with('correction layers');
});
