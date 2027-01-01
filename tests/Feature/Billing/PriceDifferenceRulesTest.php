<?php

/**
 * Phase 8C-3a (design V7.65): what a back-dated rate changes on bills that
 * are already out, who settles it and how (doc/plan/probe-8c3.php).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

/** The issued line of one flat: 280 m3 of February at 30, 8400. */
function issuedFebruary(BillingWorld $world, string $occupiedFrom = '2026-02-01'): object
{
    $flat = $world->flat('A-1', $occupiedFrom);
    $periodId = $world->february([[$flat, 280]]);
    $world->signIn('organization.admin', $world->vendorId, rowLevelSecurity: false);
    $cycle = "{$world->url}/billing-cycles/".test()->postJson("{$world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    foreach (['approved', 'issued'] as $status) {
        test()->putJson("{$cycle}/status", ['status' => $status])->assertOk();
    }
    nextRequest();

    return DB::table('invoice_lines')->join('invoices', 'invoices.id', '=', 'invoice_lines.invoice_id')->where('line_type', 'gas_charge')
        ->first(['invoice_lines.id', 'invoices.id as invoice_id', 'invoices.flat_id', 'invoices.customer_id', 'invoices.billing_cycle_id']);
}

/** @return list<array<string, mixed>> */
function differences(BillingWorld $world): array
{
    return array_map(fn (object $row): array => (array) $row, DB::select('select * from issued_price_differences(?)', [$world->buildingId]));
}

/**
 * Settles a difference as the database works it out.
 *
 * @param  array<string, mixed>  $overrides
 */
function settle(BillingWorld $world, array $overrides = []): int
{
    $found = differences($world)[0];
    unset($found['invoice_id']);
    $found['original_invoice_line_id'] = $found['invoice_line_id'];
    unset($found['invoice_line_id']);

    return DB::table('tariff_retro_adjustments')->insertGetId(['building_id' => $world->buildingId, ...$found, ...$overrides]);
}

/** A draft bill of March with the retro line of the difference (840 unless given). */
function billWithRetroLine(object $line, int $tariffId, float $amount = 840, array $invoice = []): object
{
    $invoiceId = TestRecords::invoice(TestRecords::nextBillingCycle($line->billing_cycle_id), ['flat_id' => $line->flat_id, 'customer_id' => $line->customer_id, 'consumption' => 0, 'current_reading' => 0, ...$invoice]);
    $lineId = DB::table('invoice_lines')->insertGetId(['invoice_id' => $invoiceId, 'line_type' => 'retro_adjustment', 'description' => 'February at the new rate',
        'line_total' => $amount, 'tariff_version_id' => $tariffId, 'adjusts_invoice_line_id' => $line->id]);

    return (object) ['id' => $invoiceId, 'line' => $lineId];
}

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
});

describe('what an issued bill costs at the rates of today', function () {
    it('is nothing else while no rate changed', function () {
        // Arrange
        issuedFebruary($this->world);

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences)->toBe([]);
    });

    it('differs for the days of a back-dated rate', function (float $rate, string $costs, string $difference) {
        // Arrange
        $line = issuedFebruary($this->world);
        $tariffId = TestRecords::backDatedRate($this->world->assignmentId, $rate, '2026-02-15', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences)->toHaveCount(1)->and($differences[0])->toMatchArray([
            'invoice_line_id' => $line->id, 'invoice_id' => $line->invoice_id, 'tariff_version_id' => $tariffId,
            'segment_from' => '2026-02-01', 'segment_to' => '2026-02-28', 'billed_amount' => '8400.00',
            'recalculated_amount' => $costs, 'difference' => $difference,
        ]);
    })->with(['higher' => [36, '9240.00', '840.00'], 'lower' => [24, '7560.00', '-840.00']]);

    it('shares the use since the reading before, when a month was missed', function () {
        // Arrange: 280 m3 since 1 January, 14 of 59 days at 36
        issuedFebruary($this->world, '2026-01-01');
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences[0]['difference'])->toBe('398.64');
    });

    it('leaves the missed month in the first line of the bill', function () {
        // Arrange: lines until 9 February (40 days with January) and from the 10th (19 days, 90.169492 m3)
        TestRecords::backDatedRate($this->world->assignmentId, 40, '2026-02-10', 'GAS');
        issuedFebruary($this->world, '2026-01-01');
        TestRecords::backDatedRate($this->world->assignmentId, 60, '2026-02-20', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert: 9 of those 19 days at 20 more
        expect($differences)->toHaveCount(1)->and($differences[0]['quantity'])->toBe('90.169492')
            ->and($differences[0]['difference'])->toBe('854.24');
    });

    it('is found on the line of a missed month, and on no other', function () {
        // Arrange: 280 m3 since 1 January, 30 from the 1st and 40 from 10 January
        issuedFebruary($this->world, '2026-01-01');
        $id = TestRecords::tariffVersion($this->world->assignmentId, '2026-01-10', ['tariff_code' => 'GAS', 'rate' => 40, 'effective_to' => '2026-01-31']);
        DB::table('tariff_versions')->where('tariff_code', 'GAS')->where('status', 'approved')->update(['effective_to' => '2026-01-09']);
        DB::table('tariff_versions')->where('id', $id)->update(['status' => 'approved']);
        TestRecords::backDatedRate($this->world->assignmentId, 30, '2026-02-01', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert: 22 of 31 days of January's 147.118644 m3, 10 more each
        expect($differences)->toHaveCount(1)->and($differences[0]['difference'])->toBe('1044.07');
    });

    it('takes the percentage charges of the bill along, not its fixed ones', function () {
        // Arrange
        $this->world->charge('PCT', 'percentage', 10);
        $this->world->charge('SVC', 'fixed_per_invoice', 100);
        issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences[0]['charge_difference'])->toBe('84.00');
    });

    it('is not touched by a rate from after its days', function () {
        // Arrange
        issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-03-01', 'GAS');

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences)->toBe([]);
    });

    it('is not asked for days left without a rate', function () {
        // Arrange
        issuedFebruary($this->world);
        $tariffId = TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');
        DB::table('tariff_versions')->where('id', $tariffId)->update(['status' => 'retired']);

        // Act
        $differences = differences($this->world);

        // Assert
        expect($differences)->toBe([]);
    });

    it('comes back after a waiver only when it changed', function (?float $laterRate, array $expected) {
        // Arrange
        issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');
        DB::table('tariff_retro_adjustments')->where('id', settle($this->world))->update(['status' => 'waived']);
        if ($laterRate !== null) {
            TestRecords::backDatedRate($this->world->assignmentId, $laterRate, '2026-02-22', 'GAS');
        }

        // Act
        $differences = array_column(differences($this->world), 'difference');

        // Assert
        expect($differences)->toBe($expected);
    })->with(['the same' => [null, []], 'a later rate' => [40, ['1120.00']]]);
});

describe('who settles a difference', function () {
    beforeEach(function () {
        issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');
    });

    it('is the admin of who collects the bill', function () {
        // Arrange
        $userId = $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        $id = settle($this->world);

        // Assert
        expect(DB::table('tariff_retro_adjustments')->where('id', $id)->value('created_by'))->toBe($userId);
    });

    it('is nobody else of the vendor (probe E9)', function (?string $role) {
        // Arrange
        $found = differences($this->world)[0];
        $this->world->writeAs($role, $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('tariff_retro_adjustments')->insert(['building_id' => $this->world->buildingId, 'original_invoice_line_id' => $found['invoice_line_id'],
            ...array_diff_key($found, ['invoice_line_id' => 1, 'invoice_id' => 1])]))->toThrow(QueryException::class, 'tariff.retro');
    })->with(['the manager' => ['building.manager'], 'staff' => ['organization.vendor_staff'], 'a plain member' => [null]]);

    it('is not the building\'s owner (probe E9)', function () {
        // Arrange
        $this->world->writeAs('organization.admin', $this->world->ownerId);

        // Act & Assert
        expect(fn () => settle($this->world))->toThrow(QueryException::class, 'new row violates row-level security policy for table "tariff_retro_adjustments"');
    });
});

describe('the amounts of an adjustment', function () {
    it('are the database\'s own (probe E2 to E4)', function (array $made) {
        // Arrange
        issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');

        // Act & Assert
        expect(fn () => settle($this->world, $made))->toThrow(QueryException::class, 'was billed at 8400.00 and costs 9240.00');
    })->with([
        'billed' => [['billed_amount' => 1, 'difference' => 9239]],
        'recalculated' => [['recalculated_amount' => 99999, 'difference' => 91599]],
        'quantity' => [['quantity' => 5000]],
        'charges' => [['charge_difference' => 50]],
    ]);
});

describe('a bill with a retro line', function () {
    beforeEach(function () {
        $this->line = issuedFebruary($this->world);
        $this->tariffId = TestRecords::backDatedRate($this->world->assignmentId, 36, '2026-02-15', 'GAS');
    });

    it('is approved and issued with its difference, which is then applied', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId);
        DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['adjustment_invoice_line_id' => $bill->line]);

        // Act
        TestRecords::moveInvoice($bill->id, ['approved', 'issued']);
        DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['status' => 'applied']);
        DB::statement('set constraints all immediate');

        // Assert
        expect(DB::table('invoices')->where('id', $bill->id)->value('total'))->toBe('840.00')
            ->and(differences($this->world))->toBe([]);
    });

    it('is not approved without one (probe D7)', function () {
        // Arrange
        $bill = billWithRetroLine($this->line, $this->tariffId);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($bill->id, ['approved']))
            ->toThrow(QueryException::class, "Retro line {$bill->line} of invoice");
    });

    it('is not approved for another customer', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId, invoice: ['customer_id' => TestRecords::customer($this->world->ownerId)]);
        DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['adjustment_invoice_line_id' => $bill->line]);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice($bill->id, ['approved']))
            ->toThrow(QueryException::class, 'has no pending price difference of this customer behind it');
    });

    it('charges exactly the difference (probe D2)', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId, 999);

        // Act & Assert
        expect(fn () => DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['adjustment_invoice_line_id' => $bill->line]))
            ->toThrow(QueryException::class, "Retro line {$bill->line} is 999.00, the price difference is 840.00");
    });

    it('is not issued while the difference is still pending', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId);
        DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['adjustment_invoice_line_id' => $bill->line]);
        TestRecords::moveInvoice($bill->id, ['approved', 'issued']);

        // Act & Assert
        expect(fn () => DB::statement('set constraints all immediate'))->toThrow(QueryException::class, 'a price difference on it is not applied');
    });

    it('applies nothing before it is issued', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId);
        DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['adjustment_invoice_line_id' => $bill->line]);

        // Act & Assert
        expect(fn () => DB::table('tariff_retro_adjustments')->where('id', $adjustmentId)->update(['status' => 'applied']))
            ->toThrow(QueryException::class, 'applied once the bill it is on is issued, not while it is draft');
    });

    it('keeps its difference once approved, and gives it back when void', function () {
        // Arrange
        $adjustmentId = settle($this->world);
        $bill = billWithRetroLine($this->line, $this->tariffId);
        $adjustment = fn () => DB::table('tariff_retro_adjustments')->where('id', $adjustmentId);
        $adjustment()->update(['adjustment_invoice_line_id' => $bill->line]);
        TestRecords::moveInvoice($bill->id, ['approved']);

        // Act & Assert
        expect(fn () => DB::transaction(fn () => $adjustment()->update(['status' => 'waived'])))->toThrow(QueryException::class, 'is on invoice');
        DB::table('invoices')->where('id', $bill->id)->update(['status' => 'void']);
        expect($adjustment()->update(['adjustment_invoice_line_id' => null]))->toBe(1);
    });
});

describe('a credit note for a difference', function () {
    beforeEach(function () {
        $this->line = issuedFebruary($this->world);
        TestRecords::backDatedRate($this->world->assignmentId, 24, '2026-02-15', 'GAS');
        $this->adjustmentId = settle($this->world);
        $this->note = function (float $amount, ?string $status): int {
            $id = TestRecords::creditNote($this->line->invoice_id, ['amount' => $amount]);
            if ($status !== null) {
                DB::table('credit_notes')->where('id', $id)->update(['status' => $status]);
            }

            return $id;
        };
    });

    it('settles it once approved, and then stays', function () {
        // Arrange
        $noteId = ($this->note)(840, 'approved');

        // Act
        DB::table('tariff_retro_adjustments')->where('id', $this->adjustmentId)->update(['status' => 'applied', 'credit_note_id' => $noteId]);

        // Assert
        expect(differences($this->world))->toBe([])
            ->and(fn () => DB::table('credit_notes')->where('id', $noteId)->update(['status' => 'void']))->toThrow(QueryException::class, 'tariff_retro_adjustments');
    });

    it('does not settle it otherwise (probe E5, E6)', function (float $amount, ?string $status, string $message) {
        // Arrange
        $noteId = ($this->note)($amount, $status);

        // Act & Assert
        expect(fn () => DB::table('tariff_retro_adjustments')->where('id', $this->adjustmentId)->update(['status' => 'applied', 'credit_note_id' => $noteId]))
            ->toThrow(QueryException::class, $message);
    })->with([
        'of another amount' => [1, 'approved', 'is 1.00, the price difference is -840.00'],
        'still waiting' => [840, null, 'not one that is pending_approval'],
    ]);
});
