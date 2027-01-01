<?php

/**
 * Phase 8C-1 (design V7.64): credit notes and disputes on issued invoices are
 * written by who collects them, and a dispute ends once, with an answer.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestRecords;

/** An issued invoice of the vendor for February. */
function issuedToCorrect(BillingWorld $world): int
{
    $world->startBilling();
    $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($world->buildingId, 2), ['billing_mode' => 'authorized_meter_billing']);

    return TestRecords::issuedInvoice($cycleId, ['billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $world->vendorId]);
}

/** @return array<string, mixed> */
function creditRow(int $invoiceId): array
{
    return ['invoice_id' => $invoiceId, 'credit_note_no' => 'CN-1', 'amount' => 100, 'reason' => 'Meter read twice'];
}

/** @return array<string, mixed> */
function disputeRow(object $invoice): array
{
    return ['invoice_id' => $invoice->id, 'building_id' => $invoice->building_id, 'customer_id' => $invoice->customer_id, 'dispute_no' => 'D-1', 'category' => 'reading', 'description' => 'Too high'];
}

describe('who corrects an invoice', function () {
    beforeEach(function () {
        $this->world = new BillingWorld;
        $this->invoice = DB::table('invoices')->where('id', issuedToCorrect($this->world))->first(['id', 'building_id', 'customer_id']);
        $this->rows = ['credit_notes' => creditRow($this->invoice->id), 'billing_disputes' => disputeRow($this->invoice)];
    });

    it('is who collects it', function (string $table) {
        // Arrange
        $userId = $this->world->writeAs('building.manager', $this->world->vendorId);

        // Act
        DB::table($table)->insert($this->rows[$table]);

        // Assert
        expect(DB::table($table)->value('created_by'))->toBe($userId);
    })->with(['credit_notes', 'billing_disputes']);

    it('is not the building\'s owner (probe 56)', function (string $table) {
        // Arrange
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act & Assert
        expect(fn () => DB::table($table)->insert($this->rows[$table]))
            ->toThrow(QueryException::class, "new row violates row-level security policy for table \"{$table}\"");
    })->with(['credit_notes', 'billing_disputes']);

    it('needs billing.manage', function (string $table) {
        // Arrange
        $this->world->writeAs('organization.vendor_staff', $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::table($table)->insert($this->rows[$table]))
            ->toThrow(QueryException::class, 'needs permission billing.manage');
    })->with(['credit_notes', 'billing_disputes']);

    it('lets the building\'s owner read it', function (string $table) {
        // Arrange
        DB::table($table)->insert([...$this->rows[$table], 'created_by' => TestRecords::user()]);

        // Act
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Assert
        expect(DB::table($table)->count())->toBe(1);
    })->with(['credit_notes', 'billing_disputes']);

    it('hides it from another vendor of the building', function (string $table) {
        // Arrange
        DB::table($table)->insert([...$this->rows[$table], 'created_by' => TestRecords::user()]);
        $otherId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $otherId, ['access_role' => 'gas_vendor']);

        // Act
        $this->world->writeAs('organization.admin', $otherId);

        // Assert
        expect(DB::table($table)->count())->toBe(0);
    })->with(['credit_notes', 'billing_disputes']);

    it('names who approved a credit note and when', function () {
        // Arrange
        $id = TestRecords::creditNote($this->invoice->id);
        $userId = $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        DB::table('credit_notes')->where('id', $id)->update(['status' => 'approved']);

        // Assert
        expect(DB::table('credit_notes')->where('id', $id)->first(['approved_by', 'approved_at']))
            ->approved_by->toBe($userId)->approved_at->not->toBeNull();
    });

    it('refuses another name as the approver', function () {
        // Arrange
        $id = TestRecords::creditNote($this->invoice->id);
        $otherId = TestRecords::user();
        $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('credit_notes')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $otherId]))
            ->toThrow(QueryException::class, 'approved_by must be the current user');
    });
});

it('needs module.billing in the building\'s plan', function (string $table) {
    // Arrange
    $world = new BillingWorld(['module.gas_supply']);
    $invoice = DB::table('invoices')->where('id', issuedToCorrect($world))->first(['id', 'building_id', 'customer_id']);
    $world->writeAs('organization.admin', $world->vendorId);

    // Act & Assert
    expect(fn () => DB::table($table)->insert($table === 'credit_notes' ? creditRow($invoice->id) : disputeRow($invoice)))
        ->toThrow(QueryException::class, 'has no module.billing');
})->with(['credit_notes', 'billing_disputes']);

describe('a dispute', function () {
    it('needs an issued invoice', function () {
        // Arrange
        $invoiceId = TestRecords::invoice();

        // Act & Assert
        expect(fn () => TestRecords::billingDispute($invoiceId))
            ->toThrow(QueryException::class, 'billing_disputes in status open needs it to be issued');
    });

    it('refuses an unknown category', function () {
        // Act & Assert
        expect(fn () => TestRecords::billingDispute(overrides: ['category' => 'weather']))
            ->toThrow(QueryException::class, 'ck_billing_disputes_category');
    });

    it('is open once at a time on an invoice', function () {
        // Arrange
        $invoiceId = TestRecords::issuedInvoice();
        TestRecords::billingDispute($invoiceId);

        // Act & Assert
        expect(fn () => TestRecords::billingDispute($invoiceId))->toThrow(QueryException::class, 'uq_billing_dispute_one_open');
    });

    it('may follow one that ended', function () {
        // Arrange
        $invoiceId = TestRecords::issuedInvoice();
        DB::table('billing_disputes')->where('id', TestRecords::billingDispute($invoiceId))->update(['status' => 'rejected', 'resolution' => 'The photo shows it']);

        // Act
        TestRecords::billingDispute($invoiceId);

        // Assert
        expect(DB::table('billing_disputes')->where('invoice_id', $invoiceId)->count())->toBe(2);
    });

    it('does not end without an answer (probe 33)', function (string $status, ?string $answer) {
        // Arrange
        $id = TestRecords::billingDispute();

        // Act & Assert
        expect(fn () => DB::table('billing_disputes')->where('id', $id)->update(['status' => $status, 'resolution' => $answer]))
            ->toThrow(QueryException::class, 'ck_billing_disputes_answered');
    })->with(['resolved', 'rejected', 'closed'])->with(['none' => [null], 'blank' => ['  ']]);

    it('is not opened again (probe 32)', function (string $status) {
        // Arrange
        $id = TestRecords::billingDispute();
        DB::table('billing_disputes')->where('id', $id)->update(['status' => $status, 'resolution' => 'Explained']);

        // Act & Assert
        expect(fn () => DB::table('billing_disputes')->where('id', $id)->update(['status' => 'open']))
            ->toThrow(QueryException::class, "Status transition {$status} -> open is not allowed");
    })->with(['resolved', 'rejected', 'closed']);

    it('keeps its answer and its day', function (array $change) {
        // Arrange
        $id = TestRecords::billingDispute();
        DB::table('billing_disputes')->where('id', $id)->update(['status' => 'resolved', 'resolution' => 'Explained']);

        // Act & Assert
        expect(fn () => DB::table('billing_disputes')->where('id', $id)->update($change))->toThrow(QueryException::class, 'can no longer change');
    })->with(['answer' => [['resolution' => 'Something else']], 'day' => [['resolved_at' => '2026-01-01']], 'words' => [['description' => 'Fine']]]);
});
