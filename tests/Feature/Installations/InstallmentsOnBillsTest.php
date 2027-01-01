<?php

/**
 * Installments on the monthly bills (Phase 8E-2, V7.68): which ones a bill
 * takes, and what approving, issuing and voiding it does to them. Gas is 30
 * BDT per m3; an agreement is 1000 BDT in 3 parts from 2026-02-10.
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    // An active agreement with the occupant of the flat; gives its id.
    $this->agree = function (array $flat, array $with = []): int {
        $id = TestRecords::installationAgreement($this->world->buildingId, [
            'flat_id' => $flat['flat'], 'customer_id' => (int) DB::table('flat_occupancies')->where('flat_id', $flat['flat'])->value('customer_id'),
            'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-02-10', ...$with,
        ]);
        DB::insert('insert into installation_installments (installation_agreement_id, building_id, installment_no, due_date, amount)
            select a.id, a.building_id, s.* from installation_agreements a, installation_schedule(a.principal_amount, a.installment_count, a.start_date) s where a.id = ?', [$id]);
        DB::table('installation_agreements')->where('id', $id)->update(['status' => 'active']);

        return $id;
    };
    $this->signIn = fn (bool $rowLevelSecurity = true) => $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);
    $this->preview = fn (int $periodId) => $this->getJson("{$this->world->url}/reading-periods/{$periodId}/bill-preview")->assertOk();
    $this->calculate = fn (int $periodId): string => "{$this->world->url}/billing-cycles/".
        $this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
    $this->move = function (string $cycle, array $steps): void {
        foreach ($steps as $status) {
            $this->putJson("{$cycle}/status", ['status' => $status, 'reason' => 'Checked'])->assertOk();
        }
    };
    // no => status of the parts.
    $this->parts = fn (): array => DB::table('installation_installments')->orderBy('installment_no')->pluck('status')->all();
});

dataset('installment layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('a month\'s bill', function () {
    it('has the part that is due after the gas', function (bool $rowLevelSecurity) {
        // Arrange
        $flat = $this->world->flat('A-1');
        $agreementId = ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)($rowLevelSecurity);

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.total', '933.33')->assertJsonPath('data.bills.0.lines.*.type', ['gas_charge', 'installation_emi'])
            ->assertJsonPath('data.bills.0.lines.1.description', 'Gas line installation')
            ->assertJsonPath('data.bills.0.lines.1.installment', [
                'agreement_no' => DB::table('installation_agreements')->where('id', $agreementId)->value('agreement_no'), 'no' => 1, 'of' => 3, 'due_on' => '2026-02-10',
            ]);
    })->with('installment layers');

    it('is only the part when nothing was used', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 0]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.total', '333.33')->assertJsonPath('data.unbilled', []);
    });

    it('is not made for a meter that was not read', function () {
        // Arrange
        [$read, $unread] = [$this->world->flat('A-1'), $this->world->flat('A-2')];
        ($this->agree)($unread);
        $periodId = $this->world->february([[$read, 20]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.*.flat', ['A-1'])->assertJsonPath('data.bills.0.total', '600.00')
            ->assertJsonPath('data.unbilled.0.flat', 'A-2')->assertJsonPath('data.unbilled.0.reason', 'not_read');
    });

    it('has every due part that no bill took', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $periodId = $this->world->month(3, [[$flat, 10]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert: after the gas of February, not read, and of March
        $response->assertJsonPath('data.bills.0.total', '966.66')->assertJsonPath('data.bills.0.lines.2.installment.no', 1)->assertJsonPath('data.bills.0.lines.3.installment.no', 2);
    });

    it('has, of who leaves, only what was due by then', function (string $start, string $total) {
        // Arrange
        $flat = $this->world->flat('A-1', until: '2026-02-15', closing: 10);
        ($this->agree)($flat, ['start_date' => $start]);
        $periodId = $this->world->february([]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.total', $total);
    })->with(['due on the last day' => ['2026-02-15', '633.33'], 'the next one due later that month' => ['2026-01-20', '633.33']]);

    it('has, after another vendor took over, the parts due by then on the earlier vendor\'s bill only', function (string $vendor, string $total, bool $rowLevelSecurity) {
        // Arrange: a part is due on 10 February, another vendor supplies from the 15th at 40
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $nextId = TestRecords::organization();
        DB::table('tariff_versions')->where('building_id', $this->world->buildingId)->update(['effective_to' => '2026-02-14']);
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => '2026-02-14', 'status' => 'ended']);
        TestRecords::accessGrant($this->world->buildingId, $nextId, ['access_role' => 'gas_vendor']);
        $rateId = TestRecords::tariffVersion(TestRecords::vendorAssignment($this->world->buildingId, '2026-02-15', ['vendor_organization_id' => $nextId]), '2026-02-15', ['tariff_code' => 'GAS', 'rate' => 40]);
        DB::table('tariff_versions')->where('id', $rateId)->update(['status' => 'approved']);
        $periodId = $this->world->february([[$flat, 20]]);
        $this->world->signIn('organization.admin', $vendor === 'earlier' ? $this->world->vendorId : $nextId, $rowLevelSecurity);

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.total', $total);
    })->with(['the earlier' => ['earlier', '633.33'], 'the next' => ['next', '400.00']])->with('installment layers');

    it('leaves a percentage charge on the gas alone', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        $this->world->charge('OFFICE', 'percentage', 10);
        ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.lines.*.total', ['600.00', '60.00', '333.33']);
    });

    it('has nothing of an agreement that was stopped', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        $agreementId = ($this->agree)($flat);
        DB::statement("select set_config('app.lifecycle_reason', 'Does not pay', true)");
        DB::table('installation_agreements')->where('id', $agreementId)->update(['status' => 'defaulted']);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($periodId);

        // Assert
        $response->assertJsonPath('data.bills.0.total', '600.00');
    });
});

describe('a part', function () {
    it('goes along with its bill', function (array $steps, string $status, bool $rowLevelSecurity) {
        // Arrange
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)($rowLevelSecurity);
        $cycle = ($this->calculate)($periodId);

        // Act
        ($this->move)($cycle, $steps);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        // Assert
        expect(($this->parts)())->toBe([$status, 'scheduled', 'scheduled']);
    })->with([
        'approved' => [['approved'], 'scheduled'],
        'issued' => [['approved', 'issued'], 'invoiced'],
    ])->with('installment layers');

    it('is billed once', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();
        ($this->move)(($this->calculate)($periodId), ['approved', 'issued']);
        $march = $this->world->month(3, [[$flat, 30, 20]]);
        ($this->signIn)();

        // Act
        $response = ($this->preview)($march);

        // Assert
        $response->assertJsonPath('data.bills.0.lines.*.total', ['300.00', '333.33'])->assertJsonPath('data.bills.0.lines.1.installment.no', 2);
    });

    it('is billed again after its bill was void', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();
        $cycle = ($this->calculate)($periodId);
        ($this->move)($cycle, ['approved', 'review']);
        $this->putJson("{$this->world->url}/invoices/".DB::table('invoices')->value('public_id').'/status', ['status' => 'void', 'reason' => 'Wrong'])->assertOk();

        // Act
        $this->putJson("{$cycle}/calculation")->assertOk();
        ($this->move)($cycle, ['approved', 'issued']);

        // Assert
        expect(($this->parts)()[0])->toBe('invoiced')
            ->and(DB::table('invoices')->orderBy('id')->pluck('status')->all())->toBe(['void', 'issued']);
    });

    it('waived since the calculation stops the approval until it is calculated again', function (bool $rowLevelSecurity) {
        // Arrange
        $flat = $this->world->flat('A-1');
        $agreementId = ($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)($rowLevelSecurity);
        $cycle = ($this->calculate)($periodId);
        $partId = DB::table('installation_installments')->orderBy('installment_no')->value('id');
        $this->putJson("{$this->world->url}/installation-agreements/{$agreementId}/installments/{$partId}/status", ['status' => 'waived', 'reason' => 'Goodwill'])->assertNoContent();

        // Act
        $response = $this->putJson("{$cycle}/status", ['status' => 'approved']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.installments_changed')]);
        $this->putJson("{$cycle}/calculation")->assertOk();
        ($this->move)($cycle, ['approved']);
        expect(DB::table('invoices')->where('status', 'approved')->value('total'))->toBe('600.00');
    })->with('installment layers');

    it('on an approved bill is neither waived nor cancelled', function (string $what) {
        // Arrange
        $flat = $this->world->flat('A-1');
        $agreement = "{$this->world->url}/installation-agreements/".($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();
        ($this->move)(($this->calculate)($periodId), ['approved']);
        $partId = DB::table('installation_installments')->orderBy('installment_no')->value('id');

        // Act
        $response = $what === 'waived'
            ? $this->putJson("{$agreement}/installments/{$partId}/status", ['status' => 'waived', 'reason' => 'Goodwill'])
            : $this->putJson("{$agreement}/status", ['status' => 'cancelled', 'reason' => 'Line removed']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.installment_on_bill')]);
    })->with(['waived', 'cancelled']);

    it('stays billed when its agreement is cancelled', function () {
        // Arrange
        $flat = $this->world->flat('A-1');
        $agreement = "{$this->world->url}/installation-agreements/".($this->agree)($flat);
        $periodId = $this->world->february([[$flat, 20]]);
        ($this->signIn)();
        ($this->move)(($this->calculate)($periodId), ['approved', 'issued']);

        // Act
        $response = $this->putJson("{$agreement}/status", ['status' => 'cancelled', 'reason' => 'Line removed']);

        // Assert
        $response->assertOk()->assertJsonPath('data.billed_amount', '333.33')->assertJsonPath('data.waived_amount', '666.67')
            ->assertJsonPath('data.installments.0.invoice.status', 'issued');
    });
});
