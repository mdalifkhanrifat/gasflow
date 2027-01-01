<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;

/**
 * A building of an owner organization that its gas vendor supplies and bills
 * from 2026-01-01, on a plan with the given features (Phase 8).
 */
final class BillingWorld
{
    public readonly int $ownerId;

    public readonly int $vendorId;

    public readonly int $buildingId;

    public readonly int $assignmentId;

    /** The building's API path. */
    public readonly string $url;

    /** @param  list<string>  $features */
    public function __construct(array $features = ['module.billing'])
    {
        [$this->ownerId, $this->vendorId] = [TestRecords::organization(), TestRecords::organization()];
        $this->buildingId = TestRecords::building($this->ownerId);
        TestRecords::accessGrant($this->buildingId, $this->vendorId, ['access_role' => 'gas_vendor']);
        TestRecords::buildingSubscription(['building_id' => $this->buildingId, 'plan_version_id' => TestRecords::activePlanVersion(features: $features)]);
        $this->assignmentId = TestRecords::vendorAssignment($this->buildingId, '2026-01-01', ['vendor_organization_id' => $this->vendorId]);
        $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
    }

    /** Bills the building monthly, at 30 BDT per m3 from 2026-01-01; gives the rate. */
    public function startBilling(): int
    {
        TestRecords::billingSetting($this->buildingId);

        return TestRecords::approvedTariffVersion($this->assignmentId, 'GAS');
    }

    /**
     * A meter in a new flat since 2026-01-01, its occupant billed by it since
     * 2026-02-01 or the given day (false: nobody lives there).
     *
     * @return array{flat: int, meter: int, placement: int, handover: int|null}
     */
    public function flat(string $code, string|false $occupiedFrom = '2026-02-01', ?string $until = null, float $closing = 0): array
    {
        $flatId = TestRecords::flat($this->buildingId, ['code' => $code]);
        $meterId = TestRecords::meter($this->buildingId, ['meter_number' => "M-{$code}"]);
        $placementId = TestRecords::meterAssignment($meterId, $flatId, '2026-01-01');
        $ended = $until === null ? [] : ['valid_to' => $until];
        $handoverId = $occupiedFrom === false ? null : TestRecords::meterOccupancyAssignment($placementId,
            TestRecords::occupancy($flatId, $occupiedFrom, [
                'customer_id' => TestRecords::customer($this->ownerId, ['full_name' => "Occupant of {$code}"]), ...$ended,
            ]), $occupiedFrom, [...$ended, ...($until === null ? [] : ['closing_reading' => $closing])]);

        return ['flat' => $flatId, 'meter' => $meterId, 'placement' => $placementId, 'handover' => $handoverId];
    }

    /**
     * The approved reading period of February 2026 with the last reading of
     * each meter, of a flat() and from a first one (0 when none is given).
     *
     * @param  list<array{array{meter: int, placement: int, handover: int|null}, float, 2?: float}>  $readings
     */
    public function february(array $readings): int
    {
        return $this->month(2, $readings);
    }

    /**
     * As february(), of another month of 2026.
     *
     * @param  list<array{array{meter: int, placement: int, handover: int|null}, float, 2?: float}>  $readings
     */
    public function month(int $month, array $readings): int
    {
        // Arranged as gasflow_test by nobody, also after an earlier request of the test.
        DB::statement('RESET ROLE');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        $periodId = TestRecords::readingPeriod($this->buildingId, $month);
        $lastDay = DB::table('reading_periods')->where('id', $periodId)->value('ends_on');
        foreach ($readings as $reading) {
            [$flat, $to] = $reading;
            $from = $reading[2] ?? 0;
            TestRecords::approvedMeterReading($periodId, $flat['meter'], [
                'meter_assignment_id' => $flat['placement'], 'meter_occupancy_assignment_id' => $flat['handover'],
                'previous_reading' => $from, 'current_reading' => $to, 'consumption' => $to - $from, 'reading_taken_at' => "{$lastDay} 12:00:00+06",
            ]);
        }
        foreach (['collecting', 'review', 'approved'] as $status) {
            DB::table('reading_periods')->where('id', $periodId)->update(['status' => $status]);
        }

        return $periodId;
    }

    /** An active charge of the vendor from 2026-01-01. */
    public function charge(string $code, string $calculation, float $amount): int
    {
        $id = TestRecords::chargeRule($this->buildingId, '2026-01-01', [
            'organization_id' => $this->vendorId, 'billing_mode' => 'authorized_meter_billing', 'charge_code' => $code, 'name' => $code, 'calculation_type' => $calculation, 'amount' => $amount,
        ]);
        DB::table('building_charge_rules')->where('id', $id)->update(['status' => 'active']);

        return $id;
    }

    /** A member of the organization with the role there (none: a plain member); a building role in this building. */
    public function member(?string $role, int $organizationId): User
    {
        // Arranged as gasflow_test, also after an earlier request of the test.
        DB::statement('RESET ROLE');
        $user = User::factory()->withTwoFactor()->create();
        $membershipId = TestRecords::membership($organizationId, $user->id);
        match (true) {
            $role === null => null,
            str_starts_with($role, 'building.') => TestRecords::buildingRole($membershipId, $this->buildingId, $role),
            default => TestRecords::membershipRole($membershipId, $role),
        };

        return $user;
    }

    /** Signs a new member in as a new request of the organization, under row-level security or by the application alone. */
    public function signIn(string $role, int $organizationId, bool $rowLevelSecurity = true): User
    {
        $user = $this->member($role, $organizationId);
        nextRequest();
        test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        if ($rowLevelSecurity) {
            useAppRole();
        }

        return $user;
    }

    /** Writes straight to the database as a new member with the role, as the runtime role. */
    public function writeAs(?string $role, int $organizationId): int
    {
        $user = $this->member($role, $organizationId);
        setDatabaseContext(['user_id' => $user->id, 'organization_id' => $organizationId]);
        useAppRole();

        return $user->id;
    }
}
