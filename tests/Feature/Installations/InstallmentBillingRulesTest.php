<?php

/**
 * Installments on the monthly bill (Phase 8E-1, design V7.68): who writes
 * and reads an agreement, what it must say, and that each part is billed
 * once, by its own line.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->world = new BillingWorld;
    $this->flat = $this->world->flat('A-1');
    $this->customerId = (int) DB::table('flat_occupancies')->where('flat_id', $this->flat['flat'])->value('customer_id');
    $this->agreement = fn (array $with = []): int => TestRecords::installationAgreement($this->world->buildingId,
        ['flat_id' => $this->flat['flat'], 'customer_id' => $this->customerId, 'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-09-10', ...$with]);
    // The ids of its parts, 333.33 + 333.33 + 333.34 in September, October and November.
    $this->parts = function (int $agreementId): array {
        DB::insert('insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
            select a.id, a.building_id, s.* from installation_agreements a, installation_schedule(a.principal_amount, a.installment_count, a.start_date) s where a.id = ?', [$agreementId]);

        return DB::table('installation_installments')->where('installation_agreement_id', $agreementId)->orderBy('installment_no')->pluck('id')->all();
    };
    $this->active = function (array $with = []): array {
        $agreementId = ($this->agreement)($with);
        $parts = ($this->parts)($agreementId);
        DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']);

        return $parts;
    };
    $this->set = fn (int $partId, array $values) => DB::table('installation_installments')->where('id', $partId)->update($values);
    $this->invoiceOf = fn (int $lineId): int => (int) DB::table('invoice_lines')->where('id', $lineId)->value('invoice_id');
});

describe('the schedule', function () {
    it('has equal monthly parts, the last one with the rounding', function () {
        // Act
        $parts = DB::select("select * from installation_schedule(1000, 3, '2026-01-31')");

        // Assert
        expect(array_map(fn (object $part): array => array_values((array) $part), $parts))
            ->toBe([[1, '2026-01-31', '333.33'], [2, '2026-02-28', '333.33'], [3, '2026-03-31', '333.34']]);
    });

    it('is the one an agreement starts with', function (array $change) {
        // Arrange
        $agreementId = ($this->agreement)(['principal_amount' => 900]);
        $parts = ($this->parts)($agreementId);
        ($this->set)($parts[0], ['amount' => $change['amount'] ?? 300, 'due_date' => $change['due_date'] ?? '2026-09-10']);
        ($this->set)($parts[1], ['amount' => 600 - ($change['amount'] ?? 300)]);

        // Act & Assert
        expect(fn () => DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']))
            ->toThrow(QueryException::class, 'are not equal and monthly');
    })->with(['other amounts' => [['amount' => 200]], 'another day' => [['due_date' => '2026-09-20']]]);
});

describe('an agreement', function () {
    it('is written by the vendor\'s billing staff', function (string $role) {
        // Arrange
        $this->world->writeAs($role, $this->world->vendorId);

        // Act
        $id = DB::table('installation_agreements')->insertGetId(['organization_id' => $this->world->vendorId, 'building_id' => $this->world->buildingId, 'flat_id' => $this->flat['flat'],
            'customer_id' => $this->customerId, 'agreement_no' => 'IA-1', 'description' => 'Line', 'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-09-10']);

        // Assert
        expect($id)->toBeInt();
    })->with(['building.manager', 'organization.admin']);

    it('is refused to others', function (?string $role, string $side, string $message) {
        // Arrange
        $row = (array) DB::table('installation_agreements')->find(($this->agreement)());
        $this->world->writeAs($role, $side === 'owner' ? $this->world->ownerId : $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::table('installation_agreements')->insert([...array_intersect_key($row, array_flip(
            ['organization_id', 'building_id', 'flat_id', 'customer_id', 'description', 'principal_amount', 'installment_count', 'start_date'])), 'agreement_no' => 'IA-2']))
            ->toThrow(QueryException::class, $message);
    })->with([
        'vendor caretaker' => ['building.caretaker', 'vendor', 'needs permission billing.manage'],
        'vendor without a role' => [null, 'vendor', 'needs permission billing.manage'],
        'the building\'s admin' => ['organization.admin', 'owner', 'row-level security'],
    ]);

    it('is read by its vendor and the building\'s organization only', function (string $who, int $seen) {
        // Arrange
        ($this->active)();
        $organizationId = match ($who) {
            'vendor' => $this->world->vendorId,
            'owner' => $this->world->ownerId,
            'another vendor' => TestRecords::organization(['organization_type' => 'gas_vendor']),
        };
        if ($who === 'another vendor') {
            TestRecords::accessGrant($this->world->buildingId, $organizationId, ['access_role' => 'gas_vendor']);
        }

        // Act
        $this->world->writeAs('organization.admin', $organizationId);

        // Assert
        expect([DB::table('installation_agreements')->count(), DB::table('installation_installments')->count()])->toBe([$seen, 3 * $seen]);
    })->with([['vendor', 1], ['owner', 1], ['another vendor', 0]]);

    it('refuses what does not fit', function (Closure $with, string $message) {
        // Act & Assert
        expect(fn () => ($this->agreement)($with()))->toThrow(QueryException::class, $message);
    })->with([
        'an organization that supplies no gas there' => [fn () => ['organization_id' => test()->world->ownerId], 'is not of a gas vendor of building'],
        'a flat of another building' => [fn () => ['flat_id' => TestRecords::flat(), 'customer_id' => test()->customerId], 'does not live in flat'],
        'a customer of another flat' => [fn () => ['flat_id' => test()->world->flat('B-1')['flat'], 'customer_id' => test()->customerId], 'does not live in flat'],
    ]);

    it('says who approved it and when', function () {
        // Arrange
        $agreementId = ($this->agreement)();
        ($this->parts)($agreementId);
        $userId = $this->world->writeAs('organization.admin', $this->world->vendorId);

        // Act
        DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'active']);

        // Assert
        $agreement = DB::table('installation_agreements')->find($agreementId);
        expect($agreement->approved_by)->toBe($userId)->and($agreement->approved_at)->not->toBeNull();
    });

    it('is cancelled once what is not billed is waived', function () {
        // Arrange
        $parts = ($this->active)();
        TestRecords::billInstallment($parts[0]);
        $cancel = fn () => DB::table('installation_agreements')->update(['status' => 'cancelled']);
        $refused = rescue(fn () => DB::transaction($cancel), fn (Throwable $e) => $e->getMessage(), report: false);
        DB::table('installation_installments')->whereIn('id', [$parts[1], $parts[2]])->update(['status' => 'waived']);

        // Act
        $cancel();
        ($this->set)($parts[0], ['status' => 'paid', 'paid_amount' => 333.33]);

        // Assert
        expect($refused)->toContain('installation_installments are scheduled')
            ->and(DB::table('installation_installments')->orderBy('id')->pluck('status')->all())->toBe(['paid', 'waived', 'waived']);
    });
});

describe('a part on a bill', function () {
    it('is invoiced with the bill', function () {
        // Arrange
        $parts = ($this->active)();

        // Act
        $invoiceId = TestRecords::billInstallment($parts[0]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        // Assert
        expect(DB::table('installation_installments')->where('id', $parts[0])->value('status'))->toBe('invoiced')
            ->and(DB::table('invoices')->where('id', $invoiceId)->value('total'))->toBe('333.33');
    });

    it('refuses a line that is not its own', function (array $line, Closure $invoice, string $message) {
        // Arrange
        $part = ($this->active)()[0];
        $lineId = TestRecords::installmentLine($part, $line, $invoice());

        // Act & Assert
        expect(fn () => ($this->set)($part, ['invoice_line_id' => $lineId]))->toThrow(QueryException::class, $message);
    })->with([
        'another amount' => [['unit_rate' => 50, 'line_total' => 50], fn () => [], 'is 333.33, its invoice line 50.00'],
        'a service charge' => [['line_type' => 'service_charge'], fn () => [], 'by an installation_emi line, not a service_charge line'],
        'another flat' => [[], fn () => ['flat_id' => test()->world->flat('B-1')['flat']], 'is not of the vendor, flat and customer'],
        'another customer' => [[], fn () => ['customer_id' => TestRecords::customer(test()->world->ownerId)], 'is not of the vendor, flat and customer'],
    ]);

    it('refuses a line of a month before it is due', function () {
        // Arrange: due on 10 November, billed in October
        $part = ($this->active)()[2];

        // Act & Assert
        expect(fn () => ($this->set)($part, ['invoice_line_id' => TestRecords::installmentLine($part)]))->toThrow(QueryException::class, 'is due on 2026-11-10, after the days');
    });

    it('shares its line with no other', function () {
        // Arrange
        $parts = ($this->active)();
        $lineId = TestRecords::installmentLine($parts[0]);
        ($this->set)($parts[0], ['invoice_line_id' => $lineId]);

        // Act & Assert
        expect(fn () => ($this->set)($parts[1], ['invoice_line_id' => $lineId]))->toThrow(QueryException::class, 'uq_installation_installments_line');
    });

    it('is not invoiced without an issued bill', function (bool $line, string $message) {
        // Arrange
        $part = ($this->active)()[0];

        // Act & Assert
        expect(fn () => ($this->set)($part, ['status' => 'invoiced', ...($line ? ['invoice_line_id' => TestRecords::installmentLine($part)] : [])]))
            ->toThrow(QueryException::class, $message);
    })->with([[false, 'without the invoice line that bills it'], [true, 'once its invoice is issued, not while that is draft']]);

    it('is free again once the bill is void', function () {
        // Arrange
        $part = ($this->active)()[0];
        $lineId = TestRecords::installmentLine($part);
        ($this->set)($part, ['invoice_line_id' => $lineId]);
        TestRecords::moveInvoice(($this->invoiceOf)($lineId), ['approved']);
        $refused = rescue(fn () => DB::transaction(fn () => ($this->set)($part, ['status' => 'waived'])), fn (Throwable $e) => $e->getMessage(), report: false);
        TestRecords::moveInvoice(($this->invoiceOf)($lineId), ['void']);

        // Act
        $next = TestRecords::installmentLine($part);
        ($this->set)($part, ['invoice_line_id' => $next]);

        // Assert
        expect($refused)->toContain('is on invoice')->and(DB::table('installation_installments')->where('id', $part)->value('invoice_line_id'))->toBe($next);
    });

    it('is not waived any more', function () {
        // Arrange
        $part = ($this->active)()[0];
        TestRecords::billInstallment($part);

        // Act & Assert
        expect(fn () => ($this->set)($part, ['status' => 'waived']))->toThrow(QueryException::class);
    });
});

describe('a bill with an installment line', function () {
    it('is not approved when nobody owes it', function (Closure $part) {
        // Arrange
        $partId = ($this->active)()[0];
        $lineId = TestRecords::installmentLine($partId);
        $part($partId, $lineId);

        // Act & Assert
        expect(fn () => TestRecords::moveInvoice(($this->invoiceOf)($lineId), ['approved']))->toThrow(QueryException::class, 'has no installment that is owed behind it');
    })->with([
        'no part' => [fn () => null],
        'a waived part' => [function (int $part, int $line) {
            (test()->set)($part, ['invoice_line_id' => $line]);
            (test()->set)($part, ['status' => 'waived']);
        }],
        'a line changed since' => [function (int $part, int $line) {
            (test()->set)($part, ['invoice_line_id' => $line]);
            DB::table('invoice_lines')->where('id', $line)->update(['unit_rate' => 5, 'line_total' => 5]);
        }],
    ]);

    it('is not issued while its part is not invoiced', function () {
        // Arrange
        $part = ($this->active)()[0];
        $lineId = TestRecords::installmentLine($part);
        ($this->set)($part, ['invoice_line_id' => $lineId]);

        // Act
        TestRecords::moveInvoice(($this->invoiceOf)($lineId), ['approved', 'issued']);

        // Assert
        expect(fn () => DB::statement('SET CONSTRAINTS ALL IMMEDIATE'))->toThrow(QueryException::class, 'an installment on it is not invoiced');
    });
});
