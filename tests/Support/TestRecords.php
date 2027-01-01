<?php

namespace Tests\Support;

use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows for tests on tables that have no Eloquent model yet (organizations,
 * roles, access sessions). Each method inserts one row as the runtime role
 * and returns its id; the overrides replace any column.
 */
final class TestRecords
{
    /**
     * @param  array<string, mixed>  $overrides
     */
    public static function organization(array $overrides = []): int
    {
        return (int) DB::table('organizations')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'code' => 'ORG-'.Str::upper(Str::random(8)),
            'name' => 'Northstar Gas Services',
            'organization_type' => 'gas_vendor',
            'status' => 'active',
            ...$overrides,
        ]);
    }

    /**
     * A new user's id.
     */
    public static function user(): int
    {
        return User::factory()->create()->id;
    }

    /**
     * The test role of the scope, holding no permission (tests/Fixtures).
     */
    public static function role(string $scope): int
    {
        return (int) DB::table('roles')->where('code', "{$scope}.test_role")->value('id');
    }

    /**
     * The id of a role by its code.
     */
    public static function roleId(string $code): int
    {
        return (int) DB::table('roles')->where('code', $code)->value('id');
    }

    /**
     * Gives an organization membership a role by its code.
     */
    public static function membershipRole(int $membershipId, string $roleCode): void
    {
        DB::table('membership_roles')->insert(['membership_id' => $membershipId, 'role_id' => self::roleId($roleCode)]);
    }

    /**
     * Places an organization membership in a building with a building role,
     * as a building membership id.
     */
    public static function buildingRole(int $membershipId, int $buildingId, string $roleCode): int
    {
        $buildingMembershipId = (int) DB::table('building_memberships')->insertGetId([
            'building_id' => $buildingId,
            'organization_membership_id' => $membershipId,
        ]);
        DB::table('building_membership_roles')->insert(['building_membership_id' => $buildingMembershipId, 'role_id' => self::roleId($roleCode)]);

        return $buildingMembershipId;
    }

    /**
     * A membership in the given status. Memberships follow their transitions
     * (V7.32): an invitation is written as one, and a suspended or revoked
     * membership was active first.
     */
    public static function membership(int $organizationId, int $userId, string $status = 'active'): int
    {
        $id = (int) DB::table('organization_memberships')->insertGetId([
            'organization_id' => $organizationId,
            'user_id' => $userId,
            'status' => $status === 'invited' ? 'invited' : 'active',
        ]);
        if (! in_array($status, ['invited', 'active'], true)) {
            DB::table('organization_memberships')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * An active member of the organization: a new user's membership id.
     */
    public static function member(int $organizationId): int
    {
        return self::membership($organizationId, User::factory()->create()->id);
    }

    /**
     * A member of a new tenant organization placed in that tenant's new
     * building, as a building membership id.
     */
    public static function buildingMembership(): int
    {
        $tenantId = self::organization();

        return (int) DB::table('building_memberships')->insertGetId([
            'building_id' => self::building($tenantId),
            'organization_membership_id' => self::member($tenantId),
        ]);
    }

    /**
     * A building of the given tenant organization (a new organization when
     * none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function building(?int $organizationId = null, array $overrides = []): int
    {
        return (int) DB::table('buildings')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'tenant_organization_id' => $organizationId ?? self::organization(),
            'code' => 'BLD-'.Str::upper(Str::random(8)),
            'name' => 'Lake View Tower',
            ...$overrides,
        ]);
    }

    /**
     * A gas vendor assignment of the building to a new vendor organization,
     * open-ended from the given day. Assignments follow their transitions
     * (V7.48): an ended or cancelled one was active first.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function vendorAssignment(int $buildingId, string $validFrom, array $overrides = []): int
    {
        $status = $overrides['status'] ?? 'active';
        $id = (int) DB::table('building_vendor_assignments')->insertGetId([
            'building_id' => $buildingId,
            'vendor_organization_id' => self::organization(),
            'valid_from' => $validFrom,
            ...$overrides,
            'status' => 'active',
        ]);
        if ($status !== 'active') {
            DB::table('building_vendor_assignments')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * An access grant to the building for the grantee organization, active
     * and open-ended from today unless overridden. Grants follow their
     * transitions (V7.34): a revoked or expired grant was active first.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function accessGrant(int $buildingId, int $granteeOrganizationId, array $overrides = []): int
    {
        $status = $overrides['status'] ?? 'active';
        $id = (int) DB::table('building_access_grants')->insertGetId([
            'building_id' => $buildingId,
            'building_owner_organization_id' => DB::table('buildings')->where('id', $buildingId)->value('tenant_organization_id'),
            'grantee_organization_id' => $granteeOrganizationId,
            'access_role' => 'gas_vendor',
            'valid_from' => today()->toDateString(),
            ...$overrides,
            'status' => $status === 'pending' ? 'pending' : 'active',
        ]);
        if (! in_array($status, ['pending', 'active'], true)) {
            DB::table('building_access_grants')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * A monthly version of the given SaaS plan (a new plan when none is
     * given), open-ended from the given day.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function planVersion(?int $planId = null, string $effectiveFrom = '2026-01-01', array $overrides = []): int
    {
        $planId ??= (int) DB::table('saas_plans')->insertGetId([
            'code' => 'PLAN_'.Str::upper(Str::random(8)),
            'name' => 'Test plan',
        ]);

        return (int) DB::table('plan_versions')->insertGetId([
            'saas_plan_id' => $planId,
            'version_no' => (int) DB::table('plan_versions')->where('saas_plan_id', $planId)->max('version_no') + 1,
            'billing_interval' => 'monthly',
            'price' => 1500,
            'effective_from' => $effectiveFrom,
            ...$overrides,
        ]);
    }

    /**
     * An offered (active) version of the given SaaS plan (a new plan when none
     * is given): written as a draft with its enabled features, then activated,
     * as the plan rules ask (V7.36).
     *
     * @param  list<string>  $features
     * @param  array<string, mixed>  $overrides
     */
    public static function activePlanVersion(?int $planId = null, string $effectiveFrom = '2026-01-01', array $features = ['module.billing'], array $overrides = []): int
    {
        $versionId = self::planVersion($planId, $effectiveFrom, $overrides);
        foreach ($features as $feature) {
            DB::table('plan_features')->insert(['plan_version_id' => $versionId, 'feature_code' => $feature]);
        }
        DB::table('plan_versions')->where('id', $versionId)->update(['status' => 'active']);

        return $versionId;
    }

    /**
     * A new building's subscription to a new offered plan version (14 trial
     * days, monthly), starting now, with the dates its status needs (V7.40):
     * a trial ends after the version's trial days, a running one gets a
     * current period of the version's interval (from the given start, on the
     * building's calendar). Without a status it is a trial when the version
     * has trial days, else active. A status other than trial or active is
     * reached through the enforced transitions (V7.37): past_due and grace
     * (with its end) from active, cancelled and expired from the first status
     * (cancel and end times stamped by the database).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function buildingSubscription(array $overrides = []): int
    {
        $buildingId = $overrides['building_id'] ?? self::building();
        $versionId = $overrides['plan_version_id'] ?? self::activePlanVersion(overrides: ['trial_days' => 14]);
        $trialDays = (int) DB::table('plan_versions')->where('id', $versionId)->value('trial_days');
        $status = $overrides['status'] ?? ($trialDays > 0 ? 'trial' : 'active');
        $first = match (true) {
            in_array($status, ['active', 'past_due', 'grace'], true) => 'active',
            in_array($status, ['cancelled', 'expired'], true) => $trialDays > 0 ? 'trial' : 'active',
            default => $status,
        };
        $startsAt = self::moment($overrides['starts_at'] ?? now());
        $dates = [];
        if ($first === 'trial') {
            $dates['trial_ends_at'] = self::onBuildingCalendar($buildingId, $startsAt, max($trialDays, 1).' days');
        } else {
            $periodStart = self::moment($overrides['current_period_start'] ?? $startsAt);
            $interval = DB::table('plan_versions')->where('id', $versionId)->value('billing_interval') === 'yearly' ? '1 year' : '1 month';
            $dates['current_period_start'] = $periodStart;
            $dates['current_period_end'] = self::onBuildingCalendar($buildingId, $periodStart, $interval);
        }

        $id = (int) DB::table('building_subscriptions')->insertGetId([
            'building_id' => $buildingId,
            'plan_version_id' => $versionId,
            ...$dates,
            ...$overrides,
            'starts_at' => $startsAt,
            'status' => $first,
        ]);
        $path = match ($status) {
            'past_due' => [['status' => 'past_due']],
            'grace' => [['status' => 'past_due'], ['status' => 'grace', 'grace_ends_at' => now()->addDays(7)]],
            'cancelled', 'expired' => [['status' => $status]],
            default => [],
        };
        foreach ($path as $change) {
            DB::table('building_subscriptions')->where('id', $id)->update($change);
        }

        return $id;
    }

    /**
     * The moment the given span after $from falls on, counted on the
     * building's own calendar (as the subscription rules count it).
     */
    public static function onBuildingCalendar(int $buildingId, string $from, string $span): string
    {
        return (string) DB::scalar(
            'select ((?::timestamptz at time zone b.timezone) + ?::interval) at time zone b.timezone from buildings b where b.id = ?',
            [$from, $span, $buildingId],
        );
    }

    /**
     * A moment as PostgreSQL reads it, to the microsecond and with its
     * offset, so a date computed from it matches exactly.
     */
    private static function moment(mixed $value): string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s.uP') : (string) $value;
    }

    /**
     * An issued SaaS invoice of 1,500 BDT for a new building subscription.
     * A status after issued is reached through the enforced transitions, and
     * paid or partially paid with a succeeded payment of all or 500 of the
     * total, as the status must match the payments (V7.37).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function saasInvoice(array $overrides = []): int
    {
        $status = $overrides['status'] ?? 'issued';
        $id = (int) DB::table('saas_invoices')->insertGetId([
            'building_subscription_id' => $overrides['building_subscription_id'] ?? self::buildingSubscription(),
            'invoice_no' => 'SINV-'.Str::upper(Str::random(10)),
            'subtotal' => 1500,
            'total' => 1500,
            'issued_at' => now(),
            ...$overrides,
            'status' => $status === 'draft' ? 'draft' : 'issued',
        ]);
        if (in_array($status, ['paid', 'partially_paid'], true)) {
            $total = (string) DB::table('saas_invoices')->where('id', $id)->value('total');
            self::saasPayment(['saas_invoice_id' => $id, 'status' => 'succeeded', 'paid_at' => now(),
                'currency' => DB::table('saas_invoices')->where('id', $id)->value('currency'),
                'amount' => $status === 'paid' ? $total : '500.00']);
        }
        if (! in_array($status, ['draft', 'issued'], true)) {
            DB::table('saas_invoices')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * A pending SaaS payment of 500 BDT by bKash for a new issued SaaS invoice.
     * A succeeded one needs its invoice moved in the same transaction (the
     * status check runs at COMMIT, V7.37).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function saasPayment(array $overrides = []): int
    {
        return (int) DB::table('saas_payments')->insertGetId([
            'saas_invoice_id' => $overrides['saas_invoice_id'] ?? self::saasInvoice(),
            'amount' => 500,
            'method' => 'bkash',
            ...$overrides,
        ]);
    }

    /**
     * A flat in the given building (a new building when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function flat(?int $buildingId = null, array $overrides = []): int
    {
        return (int) DB::table('flats')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'code' => 'F-'.Str::upper(Str::random(6)),
            ...$overrides,
        ]);
    }

    /**
     * A customer of the given tenant organization (a new organization when
     * none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function customer(?int $organizationId = null, array $overrides = []): int
    {
        return (int) DB::table('customers')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'tenant_organization_id' => $organizationId ?? self::organization(),
            'customer_code' => 'C-'.Str::upper(Str::random(8)),
            'full_name' => 'Rahima Begum',
            ...$overrides,
        ]);
    }

    /**
     * The occupancy of the flat by a new customer of the building's tenant
     * organization, open-ended from the given day.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function occupancy(int $flatId, string $validFrom, array $overrides = []): int
    {
        $tenantId = DB::table('flats')->join('buildings', 'buildings.id', '=', 'flats.building_id')
            ->where('flats.id', $flatId)->value('buildings.tenant_organization_id');

        return (int) DB::table('flat_occupancies')->insertGetId([
            'flat_id' => $flatId,
            'customer_id' => self::customer($tenantId),
            'occupancy_type' => 'tenant',
            'valid_from' => $validFrom,
            ...$overrides,
        ]);
    }

    /**
     * A private file of a new building.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function attachment(array $overrides = []): int
    {
        return (int) DB::table('attachments')->insertGetId([
            'building_id' => self::building(),
            'object_key' => 'evidence/'.Str::lower(Str::random(16)).'.pdf',
            'mime_type' => 'application/pdf',
            'size_bytes' => 1024,
            'sha256' => hash('sha256', Str::random()),
            ...$overrides,
        ]);
    }

    /**
     * A sub-meter in the given building (a new building when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function meter(?int $buildingId = null, array $overrides = []): int
    {
        return (int) DB::table('meters')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'meter_number' => 'M-'.Str::upper(Str::random(8)),
            'meter_type' => 'sub_meter',
            'measurement_unit' => 'm3',
            ...$overrides,
        ]);
    }

    /**
     * The meter placed in the flat of its building (no flat: a main or
     * common-area meter), open-ended from the given day.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function meterAssignment(int $meterId, ?int $flatId, string $validFrom, array $overrides = []): int
    {
        return (int) DB::table('meter_assignments')->insertGetId([
            'meter_id' => $meterId,
            'building_id' => DB::table('meters')->where('id', $meterId)->value('building_id'),
            'flat_id' => $flatId,
            'valid_from' => $validFrom,
            ...$overrides,
        ]);
    }

    /**
     * The occupancy billed for the meter assignment, open-ended from the
     * given day with an opening reading of 0.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function meterOccupancyAssignment(int $meterAssignmentId, int $flatOccupancyId, string $validFrom, array $overrides = []): int
    {
        return (int) DB::table('meter_occupancy_assignments')->insertGetId([
            'meter_assignment_id' => $meterAssignmentId,
            'flat_occupancy_id' => $flatOccupancyId,
            'flat_id' => DB::table('flat_occupancies')->where('id', $flatOccupancyId)->value('flat_id'),
            'valid_from' => $validFrom,
            'opening_reading' => 0,
            ...$overrides,
        ]);
    }

    /**
     * The given month of 2026 as an open reading period of the building (a
     * new building when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function readingPeriod(?int $buildingId = null, int $month = 10, array $overrides = []): int
    {
        $start = now()->setDate(2026, $month, 1);

        return (int) DB::table('reading_periods')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'period_year' => 2026,
            'period_month' => $month,
            'starts_on' => $start->toDateString(),
            'ends_on' => $start->endOfMonth()->toDateString(),
            ...$overrides,
        ]);
    }

    /**
     * A submitted reading in the period of a meter of the period's building (a
     * new meter when none is given): 0 → 10 at factor 1, taken now by a new
     * user, with a fresh idempotency key. It names the placement the meter has
     * on that day, unless a placement or handover is given.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function meterReading(int $readingPeriodId, ?int $meterId = null, array $overrides = []): int
    {
        $buildingId = DB::table('reading_periods')->where('id', $readingPeriodId)->value('building_id');
        $meterId ??= self::meter($buildingId);
        if (! array_key_exists('meter_assignment_id', $overrides) && ! isset($overrides['meter_occupancy_assignment_id'])) {
            $overrides['meter_assignment_id'] = DB::scalar(
                'select a.id from meter_assignments a join buildings b on b.id = a.building_id
                  where a.meter_id = ? and (?::timestamptz at time zone b.timezone)::date between a.valid_from and coalesce(a.valid_to, \'infinity\')',
                [$meterId, $overrides['reading_taken_at'] ?? now()],
            );
        }

        return (int) DB::table('meter_readings')->insertGetId([
            'reading_period_id' => $readingPeriodId,
            'building_id' => $buildingId,
            'meter_id' => $meterId,
            'previous_reading' => 0,
            'current_reading' => 10,
            'meter_factor_snapshot' => 1,
            'consumption' => 10,
            'reading_taken_at' => now(),
            'submitted_by' => self::user(),
            'idempotency_key' => (string) Str::uuid7(),
            ...$overrides,
        ]);
    }

    /**
     * As meterReading(), approved: what a revision needs.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function approvedMeterReading(int $readingPeriodId, ?int $meterId = null, array $overrides = []): int
    {
        $id = self::meterReading($readingPeriodId, $meterId, $overrides);
        DB::table('meter_readings')->where('id', $id)->update(['status' => 'approved']);

        return $id;
    }

    /**
     * A draft tariff version of the vendor assignment's vendor and building (a
     * new building with a gas vendor from 2026-01-01 when none is given): the
     * next version of tariff DOMESTIC at 30 BDT per m3 from the given day.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function tariffVersion(?int $vendorAssignmentId = null, string $effectiveFrom = '2026-01-01', array $overrides = []): int
    {
        $vendorAssignmentId ??= self::vendorAssignment(self::building(), '2026-01-01');
        $assignment = DB::table('building_vendor_assignments')->where('id', $vendorAssignmentId)->first(['building_id', 'vendor_organization_id']);
        $row = [
            'building_id' => $assignment->building_id,
            'vendor_organization_id' => $assignment->vendor_organization_id,
            'building_vendor_assignment_id' => $vendorAssignmentId,
            'tariff_code' => 'DOMESTIC',
            'name' => 'Domestic gas',
            'unit' => 'm3',
            'rate' => 30,
            'effective_from' => $effectiveFrom,
            ...$overrides,
        ];
        $row['version_no'] ??= (int) DB::table('tariff_versions')
            ->where('building_id', $row['building_id'])
            ->where('vendor_organization_id', $row['vendor_organization_id'])
            ->where('tariff_code', $row['tariff_code'])
            ->max('version_no') + 1;

        return (int) DB::table('tariff_versions')->insertGetId($row);
    }

    /**
     * The approved general tariff version of the vendor assignment for the
     * tariff code, from the assignment's start (created and approved on first
     * use).
     */
    public static function approvedTariffVersion(int $vendorAssignmentId, string $tariffCode = 'DOMESTIC'): int
    {
        $id = DB::table('tariff_versions')->where('building_vendor_assignment_id', $vendorAssignmentId)
            ->where('tariff_code', $tariffCode)->whereNull('customer_category')->whereIn('status', ['approved', 'active'])->value('id');
        if ($id !== null) {
            return (int) $id;
        }
        $id = self::tariffVersion($vendorAssignmentId, (string) DB::table('building_vendor_assignments')->where('id', $vendorAssignmentId)->value('valid_from'),
            ['tariff_code' => $tariffCode]);
        DB::table('tariff_versions')->where('id', $id)->update(['status' => 'approved']);

        return $id;
    }

    /**
     * An approved rate from the day (33 BDT from 2026-10-01 unless given),
     * which ends the ones before it, also under bills already out.
     */
    public static function backDatedRate(int $vendorAssignmentId, float $rate = 33, string $from = '2026-10-01', string $tariffCode = 'DOMESTIC'): int
    {
        DB::table('tariff_versions')->where('building_vendor_assignment_id', $vendorAssignmentId)->where('tariff_code', $tariffCode)
            ->whereIn('status', ['approved', 'active'])->where(fn ($query) => $query->whereNull('effective_to')->orWhere('effective_to', '>=', $from))
            ->update(['effective_to' => now()->parse($from)->subDay()->toDateString()]);
        $id = self::tariffVersion($vendorAssignmentId, $from, ['tariff_code' => $tariffCode, 'rate' => $rate]);
        DB::table('tariff_versions')->where('id', $id)->update(['status' => 'approved']);

        return $id;
    }

    /**
     * A fixed service charge of 100 BDT per invoice in the building (a new
     * building when none is given) from the given day, active unless another
     * status is given: what the building's owner adds to the cost it shares,
     * unless the overrides name another collector and stream (V7.61).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function chargeRule(?int $buildingId = null, string $effectiveFrom = '2026-01-01', array $overrides = []): int
    {
        $buildingId ??= self::building();
        $id = (int) DB::table('building_charge_rules')->insertGetId([
            'building_id' => $buildingId,
            'organization_id' => $overrides['organization_id'] ?? DB::table('buildings')->where('id', $buildingId)->value('tenant_organization_id'),
            'billing_mode' => 'internal_cost_allocation',
            'charge_code' => 'SERVICE',
            'name' => 'Service charge',
            'calculation_type' => 'fixed_per_invoice',
            'amount' => 100,
            'effective_from' => $effectiveFrom,
            ...$overrides,
            'status' => 'draft',
        ]);
        $status = $overrides['status'] ?? 'active';
        if ($status !== 'draft') {
            DB::table('building_charge_rules')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * A recorded gas supply change of the tariff version's building, vendor
     * and price, taking effect on the given day (changed at 10:00 that day
     * in Dhaka).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function supplyChange(int $tariffVersionId, string $effectiveOn, array $overrides = []): int
    {
        $tariff = DB::table('tariff_versions')->where('id', $tariffVersionId)
            ->first(['building_id', 'vendor_organization_id', 'building_vendor_assignment_id']);

        return (int) DB::table('supply_changes')->insertGetId([
            'building_id' => $tariff->building_id,
            'vendor_organization_id' => $tariff->vendor_organization_id,
            'building_vendor_assignment_id' => $tariff->building_vendor_assignment_id,
            'tariff_version_id' => $tariffVersionId,
            'changed_at' => "{$effectiveOn} 10:00:00+06",
            'effective_on' => $effectiveOn,
            'reason' => 'vendor_changed',
            ...$overrides,
        ]);
    }

    /**
     * A meter reading taken at the supply change.
     */
    public static function supplyChangeReading(int $supplyChangeId, int $meterId, float|string $reading): int
    {
        return (int) DB::table('supply_change_readings')->insertGetId([
            'supply_change_id' => $supplyChangeId,
            'building_id' => DB::table('supply_changes')->where('id', $supplyChangeId)->value('building_id'),
            'meter_id' => $meterId,
            'reading' => $reading,
        ]);
    }

    /**
     * The given month of 2026 as an approved reading period of the building
     * (a new building when none is given), ready to be billed.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function approvedReadingPeriod(?int $buildingId = null, int $month = 10, array $overrides = []): int
    {
        $id = self::readingPeriod($buildingId, $month, $overrides);
        foreach (['collecting', 'review', 'approved'] as $status) {
            DB::table('reading_periods')->where('id', $id)->update(['status' => $status]);
        }

        return $id;
    }

    /**
     * An approved period of the building in which its main meter (a new one
     * when none is given) and a new sub-meter were read.
     *
     * @return array{int, int} the period and the main meter
     */
    public static function reconcilablePeriod(int $buildingId, int $month = 10, ?int $mainMeterId = null, float $main = 100, float $submeters = 96): array
    {
        $mainMeterId ??= self::meter($buildingId, ['meter_type' => 'main']);
        $periodId = self::readingPeriod($buildingId, $month);
        $submittedBy = DB::scalar('select app_current_user_id()') ?? self::user();
        self::approvedMeterReading($periodId, $mainMeterId, ['current_reading' => $main, 'consumption' => $main, 'submitted_by' => $submittedBy]);
        self::approvedMeterReading($periodId, null, ['current_reading' => $submeters, 'consumption' => $submeters, 'submitted_by' => $submittedBy]);
        foreach (['collecting', 'review', 'approved'] as $status) {
            DB::table('reading_periods')->where('id', $periodId)->update(['status' => $status]);
        }

        return [$periodId, $mainMeterId];
    }

    /**
     * A billing setting of the building (a new building when none is given)
     * for authorized meter billing: monthly from the 1st, from the given day.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function billingSetting(?int $buildingId = null, string $effectiveFrom = '2026-01-01', array $overrides = []): int
    {
        return (int) DB::table('building_billing_settings')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'billing_mode' => 'authorized_meter_billing',
            'effective_from' => $effectiveFrom,
            'frequency' => 'monthly',
            ...$overrides,
        ]);
    }

    /**
     * The draft billing cycle of the reading period's building and month (a
     * new approved October 2026 period of a new building when none is given),
     * due 15 days after the month, under the stream's billing setting of the
     * period's first day (a new monthly one from 2026-01-01 when none).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function billingCycle(?int $readingPeriodId = null, array $overrides = []): int
    {
        $period = DB::table('reading_periods')->where('id', $readingPeriodId ?? self::approvedReadingPeriod())->first();
        $mode = $overrides['billing_mode'] ?? 'authorized_meter_billing';
        $settingId = $overrides['billing_setting_id'] ?? DB::selectOne('select (building_billing_setting_on(?, ?, ?)).id', [$period->building_id, $mode, $period->starts_on])->id
            ?? self::billingSetting($period->building_id, '2026-01-01', ['billing_mode' => $mode]);

        return (int) DB::table('billing_cycles')->insertGetId([
            'building_id' => $period->building_id,
            'reading_period_id' => $period->id,
            'billing_setting_id' => $settingId,
            'period_year' => $period->period_year,
            'period_month' => $period->period_month,
            'billing_mode' => $mode,
            'starts_on' => $period->starts_on,
            'ends_on' => $period->ends_on,
            'due_on' => now()->parse($period->ends_on)->addDays(15)->toDateString(),
            'vendor_organization_id' => $mode === 'authorized_meter_billing' ? self::vendorOf($period->building_id) : null,
            ...$overrides,
        ]);
    }

    /** The building's first gas vendor (a new one from 2026-01-01 when it has none). */
    public static function vendorOf(int $buildingId): int
    {
        $vendorId = fn () => DB::table('building_vendor_assignments')->where('building_id', $buildingId)->orderBy('id')->value('vendor_organization_id');

        return (int) ($vendorId() ?? [self::vendorAssignment($buildingId, '2026-01-01'), $vendorId()][1]);
    }

    /**
     * A draft invoice without lines (amounts 0) in the billing cycle (a new cycle when none
     * is given) for a new flat of its building and a new customer of the
     * building's tenant (the occupant when a billed occupancy is given),
     * billed for the building's first gas vendor assignment (a new one from
     * 2026-01-01 when the building has none). A draft cycle starts calculating.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function invoice(?int $billingCycleId = null, array $overrides = []): int
    {
        $cycle = DB::table('billing_cycles')->where('id', $billingCycleId ?? self::billingCycle())->first();
        self::moveBillingCycle($cycle->id, 'calculating');
        $tenantId = DB::table('buildings')->where('id', $cycle->building_id)->value('tenant_organization_id');
        $assignmentId = DB::table('building_vendor_assignments')->where('building_id', $cycle->building_id)->min('id')
            ?? self::vendorAssignment($cycle->building_id, '2026-01-01');

        return (int) DB::table('invoices')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'building_id' => $cycle->building_id,
            'billing_cycle_id' => $cycle->id,
            'flat_id' => self::flat($cycle->building_id),
            'customer_id' => isset($overrides['meter_occupancy_assignment_id'])
                ? DB::table('meter_occupancy_assignments')->join('flat_occupancies', 'flat_occupancies.id', '=', 'meter_occupancy_assignments.flat_occupancy_id')
                    ->where('meter_occupancy_assignments.id', $overrides['meter_occupancy_assignment_id'])->value('flat_occupancies.customer_id')
                : self::customer($tenantId),
            'gas_vendor_organization_id' => DB::table('building_vendor_assignments')->where('id', $assignmentId)->value('vendor_organization_id'),
            'gas_vendor_name_snapshot' => 'Northstar Gas Services',
            'building_vendor_assignment_id' => $assignmentId,
            'invoice_no' => 'INV-'.Str::upper(Str::random(10)),
            'billing_mode' => $cycle->billing_mode,
            'customer_name_snapshot' => 'Rahima Begum',
            'flat_code_snapshot' => 'A-1',
            'unit_snapshot' => 'm3',
            'consumption' => 100,
            ...$overrides,
        ]);
    }

    /**
     * A gas line of the invoice for the first ten days of its cycle: 100 m3 at 30 BDT,
     * split by the daily average, priced with the given tariff version (the
     * approved DOMESTIC rate of the invoice's vendor assignment when none is
     * given). A draft without a handover gets one that used its consumption.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function gasChargeLine(int $invoiceId, ?int $tariffVersionId = null, array $overrides = []): int
    {
        self::meterUseOf($invoiceId);
        $startsOn = DB::table('invoices')->join('billing_cycles', 'billing_cycles.id', '=', 'invoices.billing_cycle_id')->where('invoices.id', $invoiceId)->value('starts_on');

        return (int) DB::table('invoice_lines')->insertGetId([
            'invoice_id' => $invoiceId,
            'line_type' => 'gas_charge',
            'description' => 'Gas at 30.00',
            'quantity' => 100,
            'unit' => 'm3',
            'unit_rate' => 30,
            'line_total' => 3000,
            'tariff_version_id' => $tariffVersionId ?? self::approvedTariffVersion(
                (int) DB::table('invoices')->where('id', $invoiceId)->value('building_vendor_assignment_id'),
            ),
            'segment_from' => $startsOn,
            'segment_to' => now()->parse($startsOn)->addDays(9)->toDateString(),
            'split_method' => 'days',
            ...$overrides,
        ]);
    }

    /**
     * Gives a draft invoice without a handover a meter of its flat whose
     * occupant, the invoice's customer, used its consumption on the first ten
     * days of the cycle and then left.
     */
    public static function meterUseOf(int $invoiceId): void
    {
        $invoice = DB::table('invoices')->join('billing_cycles', 'billing_cycles.id', '=', 'invoices.billing_cycle_id')->where('invoices.id', $invoiceId)
            ->first(['invoices.status', 'invoices.building_id', 'flat_id', 'customer_id', 'consumption', 'meter_occupancy_assignment_id', 'starts_on']);
        if ($invoice === null || $invoice->status !== 'draft' || $invoice->meter_occupancy_assignment_id !== null) {
            return;
        }

        $days = ['valid_to' => now()->parse($invoice->starts_on)->addDays(9)->toDateString()];
        $placementId = self::meterAssignment(self::meter($invoice->building_id), $invoice->flat_id, $invoice->starts_on, $days);
        $occupancyId = self::occupancy($invoice->flat_id, $invoice->starts_on, ['customer_id' => $invoice->customer_id, ...$days]);
        DB::table('invoices')->where('id', $invoiceId)->update([
            'meter_assignment_id' => $placementId,
            'meter_occupancy_assignment_id' => self::meterOccupancyAssignment($placementId, $occupancyId, $invoice->starts_on,
                ['closing_reading' => $invoice->consumption, ...$days]),
            'previous_reading' => 0,
            'current_reading' => $invoice->consumption,
        ]);
    }

    /** The building's cycle of the same stream in the month after the given one (a new one when there is none): an approved cycle takes no more invoices. */
    public static function nextBillingCycle(int $billingCycleId): int
    {
        $cycle = DB::table('billing_cycles')->where('id', $billingCycleId)->first();
        $stream = ['building_id' => $cycle->building_id, 'billing_mode' => $cycle->billing_mode, 'period_year' => 2026, 'period_month' => $cycle->period_month + 1];

        return (int) (DB::table('billing_cycles')->where($stream)->value('id')
            ?? self::billingCycle(self::approvedReadingPeriod($cycle->building_id, $cycle->period_month + 1), ['billing_mode' => $cycle->billing_mode]));
    }

    /** Moves the cycle forward to the status, step by step; one already there or further stays. */
    public static function moveBillingCycle(int $billingCycleId, string $status): void
    {
        $steps = ['draft', 'calculating', 'review', 'approved', 'issued', 'locked'];
        $now = array_search(DB::table('billing_cycles')->where('id', $billingCycleId)->value('status'), $steps, true);
        $target = array_search($status, $steps, true);
        for ($step = $now === false ? $target : $now; $step < $target; $step++) {
            DB::table('billing_cycles')->where('id', $billingCycleId)->update(['status' => $steps[$step + 1]]);
        }
    }

    /**
     * Moves a draft invoice along the given statuses, first filling its
     * amounts from its lines with invoice_line_totals(), as the billing
     * action does. Its cycle goes to the step that lets it: in review to
     * approve it, approved to issue it (due in 15 days).
     *
     * @param  list<string>  $statuses
     */
    public static function moveInvoice(int $invoiceId, array $statuses): void
    {
        $totals = (array) DB::selectOne('select * from invoice_line_totals(?)', [$invoiceId]);
        DB::table('invoices')->where('id', $invoiceId)->where('status', 'draft')->update($totals);
        $cycleId = (int) DB::table('invoices')->where('id', $invoiceId)->value('billing_cycle_id');
        foreach ($statuses as $status) {
            match ($status) {
                'approved' => self::moveBillingCycle($cycleId, 'review'),
                'issued' => self::moveBillingCycle($cycleId, 'approved'),
                default => null,
            };
            DB::table('invoices')->where('id', $invoiceId)->update(['status' => $status, ...($status === 'issued' ? ['due_at' => in_array('overdue', $statuses, true) ? now()->subDay() : now()->addDays(15)] : [])]);
        }
    }

    /**
     * An issued invoice of 3,000 BDT with one gas line, in the billing cycle
     * (a new cycle when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function issuedInvoice(?int $billingCycleId = null, array $overrides = []): int
    {
        $id = self::invoice($billingCycleId, $overrides);
        self::gasChargeLine($id);
        self::moveInvoice($id, ['approved', 'issued']);

        return $id;
    }

    /** An issuedInvoice() that was due yesterday, and is overdue. */
    public static function overdueInvoice(): int
    {
        $id = self::invoice();
        self::gasChargeLine($id);
        self::moveInvoice($id, ['approved', 'issued', 'overdue']);

        return $id;
    }

    /**
     * A credit note of 200 BDT on the invoice (a new issued invoice of 3,000
     * BDT when none is given), raised by a new user and waiting for approval.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function creditNote(?int $invoiceId = null, array $overrides = []): int
    {
        return (int) DB::table('credit_notes')->insertGetId([
            'invoice_id' => $invoiceId ?? self::issuedInvoice(),
            'credit_note_no' => 'CN-'.Str::upper(Str::random(10)),
            'amount' => 200,
            'reason' => 'Meter read twice',
            'created_by' => self::user(),
            ...$overrides,
        ]);
    }

    /**
     * An open dispute of the invoice's customer about the invoice (a new
     * issued invoice when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function billingDispute(?int $invoiceId = null, array $overrides = []): int
    {
        $invoice = DB::table('invoices')->where('id', $invoiceId ?? self::issuedInvoice())->first(['id', 'building_id', 'customer_id']);

        return (int) DB::table('billing_disputes')->insertGetId([
            'building_id' => $invoice->building_id,
            'invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id,
            'dispute_no' => 'DSP-'.Str::upper(Str::random(10)),
            'category' => 'reading',
            'description' => 'The reading on the bill is higher than my meter shows.',
            ...$overrides,
        ]);
    }

    /**
     * The pending retro difference of the gas line under the tariff version
     * of its building: the line's days and quantity, billed 3,000 BDT,
     * recalculated 3,300 BDT.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function retroAdjustment(int $originalLineId, int $tariffVersionId, array $overrides = []): int
    {
        $line = DB::table('invoice_lines')->where('id', $originalLineId)->first(['segment_from', 'segment_to', 'quantity']);

        return (int) DB::table('tariff_retro_adjustments')->insertGetId([
            'building_id' => DB::table('tariff_versions')->where('id', $tariffVersionId)->value('building_id'),
            'tariff_version_id' => $tariffVersionId,
            'original_invoice_line_id' => $originalLineId,
            'segment_from' => $line->segment_from,
            'segment_to' => $line->segment_to,
            'quantity' => $line->quantity,
            'billed_amount' => 3000,
            'recalculated_amount' => 3300,
            'difference' => 300,
            ...$overrides,
        ]);
    }

    /**
     * A cash payment of 3,000 BDT by a new customer of the building's tenant
     * (a new building when none is given), as initiated, collected by the
     * building's owner organization for its internal cost allocation. A
     * payment written as already received gets its receive time (now).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function payment(?int $buildingId = null, array $overrides = []): int
    {
        $buildingId ??= self::building();
        $ownerId = (int) DB::table('buildings')->where('id', $buildingId)->value('tenant_organization_id');
        if (in_array($overrides['status'] ?? null, ['succeeded', 'reversed', 'refunded'], true)) {
            $overrides['received_at'] ??= now();
        }

        return (int) DB::table('payments')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'building_id' => $buildingId,
            'customer_id' => $overrides['customer_id'] ?? self::customer($ownerId),
            'payment_no' => 'PAY-'.Str::upper(Str::random(10)),
            'amount' => 3000,
            'method' => 'cash',
            'billing_mode' => 'internal_cost_allocation',
            'payee_organization_id' => $ownerId,
            ...$overrides,
        ]);
    }

    /**
     * An initiated bKash attempt for the whole payment (a new payment when
     * none is given), with a new idempotency key.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function paymentAttempt(?int $paymentId = null, array $overrides = []): int
    {
        $payment = DB::table('payments')->where('id', $paymentId ?? self::payment())->first(['id', 'amount', 'currency']);

        return (int) DB::table('payment_attempts')->insertGetId([
            'payment_id' => $payment->id,
            'provider' => 'bkash',
            'idempotency_key' => (string) Str::uuid(),
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            ...$overrides,
        ]);
    }

    /**
     * A succeeded cash payment of 3,000 BDT by the invoice's customer in the
     * invoice's building, received now by whoever collects the invoice: its
     * gas vendor for authorized billing, the building's owner for internal
     * cost allocation.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function receivedPayment(int $invoiceId, array $overrides = []): int
    {
        $invoice = DB::table('invoices')->join('buildings', 'buildings.id', '=', 'invoices.building_id')
            ->where('invoices.id', $invoiceId)
            ->first(['invoices.building_id', 'invoices.customer_id', 'invoices.billing_mode', 'invoices.gas_vendor_organization_id', 'buildings.tenant_organization_id']);

        return self::payment($invoice->building_id, [
            'customer_id' => $invoice->customer_id,
            'billing_mode' => $invoice->billing_mode,
            'payee_organization_id' => $invoice->billing_mode === 'authorized_meter_billing'
                ? $invoice->gas_vendor_organization_id
                : $invoice->tenant_organization_id,
            'status' => 'succeeded',
            'received_at' => now(),
            ...$overrides,
        ]);
    }

    /**
     * 1,000 BDT of the payment (a new received payment of the invoice's
     * customer when none is given) settling the invoice (a new issued
     * invoice of 3,000 BDT when none is given), for the invoice's customer
     * and billing mode.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function paymentAllocation(?int $invoiceId = null, ?int $paymentId = null, array $overrides = []): int
    {
        $invoice = DB::table('invoices')->where('id', $invoiceId ?? self::issuedInvoice())->first(['id', 'building_id', 'customer_id', 'billing_mode']);

        return (int) DB::table('payment_allocations')->insertGetId([
            'payment_id' => $paymentId ?? self::receivedPayment($invoice->id),
            'invoice_id' => $invoice->id,
            'building_id' => $invoice->building_id,
            'customer_id' => $invoice->customer_id,
            'billing_mode' => $invoice->billing_mode,
            'amount' => 1000,
            ...$overrides,
        ]);
    }

    /**
     * Settles the issued invoice as the payment action does: a received
     * payment of the given amount (the whole due when none is given) is
     * allocated to it, and the invoice moves to paid or partially paid in
     * the same transaction. Returns the allocation.
     */
    public static function payInvoice(int $invoiceId, float|string|null $amount = null): int
    {
        $amount ??= DB::selectOne('select due from invoice_balance(?)', [$invoiceId])->due;
        $allocationId = self::paymentAllocation($invoiceId, self::receivedPayment($invoiceId, ['amount' => $amount]), ['amount' => $amount]);
        $due = (float) DB::selectOne('select due from invoice_balance(?)', [$invoiceId])->due;
        DB::table('invoices')->where('id', $invoiceId)->update(['status' => $due > 0 ? 'partially_paid' : 'paid']);

        return $allocationId;
    }

    /**
     * A requested refund of 500 BDT from the payment (a new succeeded
     * payment of 3,000 BDT when none is given), raised by a new user.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function refund(?int $paymentId = null, array $overrides = []): int
    {
        return (int) DB::table('refunds')->insertGetId([
            'payment_id' => $paymentId ?? self::payment(overrides: ['status' => 'succeeded', 'received_at' => now()]),
            'refund_no' => 'RF-'.Str::upper(Str::random(10)),
            'amount' => 500,
            'reason' => 'Paid twice',
            'created_by' => self::user(),
            ...$overrides,
        ]);
    }

    /**
     * A refund of the payment's unallocated money (or the given amount),
     * approved, processed and completed. Returns the refund.
     */
    public static function completeRefund(int $paymentId, float|string|null $amount = null): int
    {
        $amount ??= DB::selectOne('select unallocated from payment_balance(?)', [$paymentId])->unallocated;
        $id = self::refund($paymentId, ['amount' => $amount]);
        DB::table('refunds')->where('id', $id)->update(['status' => 'approved']);
        DB::table('refunds')->where('id', $id)->update(['status' => 'processing']);
        DB::table('refunds')->where('id', $id)->update(['status' => 'completed', 'processed_at' => now(), 'method' => 'cash']);

        return $id;
    }

    /**
     * An asset account (BDT) of the organization (a new one when none is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function financialAccount(?int $organizationId = null, array $overrides = []): int
    {
        return (int) DB::table('financial_accounts')->insertGetId([
            'organization_id' => $organizationId ?? self::organization(),
            'code' => 'A-'.Str::upper(Str::random(6)),
            'name' => 'Accounts receivable',
            'account_type' => 'asset',
            ...$overrides,
        ]);
    }

    /**
     * A draft journal (BDT, today) of the organization (a new one when none
     * is given) for a new invoice source.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function journal(?int $organizationId = null, array $overrides = []): int
    {
        return (int) DB::table('financial_journals')->insertGetId([
            'organization_id' => $organizationId ?? self::organization(),
            'journal_no' => 'J-'.Str::upper(Str::random(10)),
            'journal_date' => today()->toDateString(),
            'source_type' => 'invoice',
            'source_id' => random_int(1, PHP_INT_MAX),
            ...$overrides,
        ]);
    }

    /**
     * One side of a journal: a debit (positive amount) or credit (negative
     * amount) on the account, in the journal's organization.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function journalLine(int $journalId, int $accountId, float|int $amount, array $overrides = []): int
    {
        return (int) DB::table('financial_journal_lines')->insertGetId([
            'journal_id' => $journalId,
            'account_id' => $accountId,
            'organization_id' => DB::table('financial_journals')->where('id', $journalId)->value('organization_id'),
            'debit' => max($amount, 0),
            'credit' => max(-$amount, 0),
            ...$overrides,
        ]);
    }

    /**
     * A draft journal of the organization with two balanced lines: the
     * amount debited to a receivable and credited to a revenue account.
     */
    public static function balancedJournal(?int $organizationId = null, float|int $amount = 100): int
    {
        $organizationId ??= self::organization();
        $id = self::journal($organizationId);
        self::journalLine($id, self::financialAccount($organizationId), $amount);
        self::journalLine($id, self::financialAccount($organizationId, ['name' => 'Gas revenue', 'account_type' => 'revenue']), -$amount);

        return $id;
    }

    /**
     * The financial transaction of the posted journal: its organization,
     * source, currency and debit total, as a SaaS subscription payment (a
     * type that names no invoice or payment).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function financialTransaction(int $journalId, array $overrides = []): int
    {
        $journal = DB::table('financial_journals')->where('id', $journalId)->first();

        return (int) DB::table('financial_transactions')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()),
            'transaction_no' => 'FT-'.Str::upper(Str::random(10)),
            'organization_id' => $journal->organization_id,
            'building_id' => $journal->building_id,
            'journal_id' => $journal->id,
            'transaction_type' => 'saas_subscription_paid',
            'direction' => 'debit',
            'amount' => DB::table('financial_journal_lines')->where('journal_id', $journalId)->sum('debit'),
            'currency' => $journal->currency,
            'source_type' => $journal->source_type,
            'source_id' => $journal->source_id,
            ...$overrides,
        ]);
    }

    /**
     * A balanced journal of the organization, posted with its financial
     * transaction, as the posting service does. Returns the journal.
     */
    public static function postedEntry(?int $organizationId = null, float|int $amount = 100): int
    {
        $id = self::balancedJournal($organizationId, $amount);
        DB::table('financial_journals')->where('id', $id)->update(['status' => 'posted', 'posted_at' => now()]);
        self::financialTransaction($id);

        return $id;
    }

    /**
     * A draft reversal journal of the journal: source journal_reversal, the
     * original's lines with their sides swapped (or the given amount on two
     * new accounts when one is given). Returns the reversal journal.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function reversalJournal(int $originalId, ?int $amount = null, array $overrides = []): int
    {
        $original = DB::table('financial_journals')->where('id', $originalId)->first();
        $id = self::journal((int) $original->organization_id, [
            'source_type' => 'journal_reversal', 'source_id' => $originalId, 'reversal_of_journal_id' => $originalId, ...$overrides,
        ]);
        if ($amount !== null) {
            self::journalLine($id, self::financialAccount((int) $original->organization_id), $amount);
            self::journalLine($id, self::financialAccount((int) $original->organization_id), -$amount);

            return $id;
        }
        foreach (DB::table('financial_journal_lines')->where('journal_id', $originalId)->get() as $line) {
            self::journalLine($id, (int) $line->account_id, (float) $line->credit - (float) $line->debit);
        }

        return $id;
    }

    /**
     * A login of the given user (a new user when none is given). Row-level
     * security lets a session be written by its own user, so app.user_id is
     * set for this transaction. A session in an organization needs its user to
     * work there (V7.29), so the user gets an active membership of it first.
     * A session is inserted active; an ended, expired or revoked one gets
     * there through its transition, with the end and the reason its status
     * needs (V7.38).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function accessSession(?int $userId = null, array $overrides = []): int
    {
        $userId ??= User::factory()->create()->id;
        $organizationId = $overrides['organization_id'] ?? null;
        if (is_int($organizationId)
            && ! DB::table('organization_memberships')->where(['organization_id' => $organizationId, 'user_id' => $userId])->exists()) {
            self::membership($organizationId, $userId);
        }
        DB::select("select set_config('app.user_id', ?, true)", [(string) $userId]);

        $status = $overrides['status'] ?? 'active';
        $end = array_intersect_key($overrides, array_flip(['ended_at', 'end_reason']));
        $id = (int) DB::table('access_sessions')->insertGetId([
            'user_id' => $userId,
            'client_type' => 'browser',
            ...array_diff_key($overrides, ['status' => true, 'ended_at' => true, 'end_reason' => true]),
            ...($status === 'active' ? $end : []),
        ]);
        if ($status !== 'active') {
            DB::table('access_sessions')->where('id', $id)->update([
                'status' => $status,
                'ended_at' => $end['ended_at'] ?? now(),
                'end_reason' => $end['end_reason'] ?? ($status === 'ended' ? 'logout' : $status),
            ]);
        }

        return $id;
    }

    /**
     * An installed PWA of the given user (a new user when none is given).
     */
    public static function userDevice(?int $userId = null): int
    {
        return (int) DB::table('user_devices')->insertGetId([
            'user_id' => $userId ?? User::factory()->create()->id,
            'device_uuid' => (string) Str::uuid(),
            'client_type' => 'pwa',
            'platform' => 'android',
        ]);
    }

    /**
     * A draft installation agreement of the building (a new building when
     * none is given) by its first gas vendor, with the occupant of a new flat
     * unless given: 12 000 BDT in 12 parts from 2026-01-01, with a fresh
     * agreement number.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function installationAgreement(?int $buildingId = null, array $overrides = []): int
    {
        $buildingId ??= self::building();
        $flatId = $overrides['flat_id'] ?? self::flat($buildingId);
        $customerId = $overrides['customer_id'] ?? null;
        if ($customerId === null || ! isset($overrides['flat_id'])) {
            $occupancyId = self::occupancy($flatId, '2026-01-01', $customerId === null ? [] : ['customer_id' => $customerId]);
            $customerId = (int) DB::table('flat_occupancies')->where('id', $occupancyId)->value('customer_id');
        }

        return (int) DB::table('installation_agreements')->insertGetId([
            'organization_id' => self::vendorOf($buildingId),
            'building_id' => $buildingId,
            'agreement_no' => 'IA-'.Str::random(10),
            'description' => 'Gas line installation',
            'principal_amount' => 12000,
            'installment_count' => 12,
            'start_date' => '2026-01-01',
            ...$overrides,
            'flat_id' => $flatId,
            'customer_id' => $customerId,
        ]);
    }

    /**
     * Installment part number $no of the agreement (a new agreement when none
     * is given): 1 000 BDT due on the first of month $no of 2026.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function installment(?int $agreementId = null, int $no = 1, array $overrides = []): int
    {
        $agreementId ??= self::installationAgreement();

        return (int) DB::table('installation_installments')->insertGetId([
            'installation_agreement_id' => $agreementId,
            'building_id' => DB::table('installation_agreements')->where('id', $agreementId)->value('building_id'),
            'installment_no' => $no,
            'due_date' => sprintf('2026-%02d-01', min($no, 12)),
            'amount' => 1000,
            ...$overrides,
        ]);
    }

    /**
     * The line that bills the installment, on a draft invoice without gas of
     * its vendor, flat and customer (October 2026, or the month after the
     * building's last issued one).
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $invoice
     */
    public static function installmentLine(int $installmentId, array $line = [], array $invoice = []): int
    {
        $part = DB::table('installation_installments as p')->join('installation_agreements as a', 'a.id', '=', 'p.installation_agreement_id')
            ->where('p.id', $installmentId)->first(['p.amount', 'a.building_id', 'a.flat_id', 'a.customer_id']);
        $cycle = DB::table('billing_cycles')->where('building_id', $part->building_id)->orderByDesc('id')->first();
        $cycleId = match (true) {
            $cycle === null => self::billingCycle(self::approvedReadingPeriod($part->building_id)),
            in_array($cycle->status, ['draft', 'calculating', 'review'], true) => $cycle->id,
            default => self::nextBillingCycle($cycle->id),
        };

        return (int) DB::table('invoice_lines')->insertGetId([
            'invoice_id' => self::invoice($cycleId, ['flat_id' => $part->flat_id, 'customer_id' => $part->customer_id, 'consumption' => 0, 'current_reading' => 0, ...$invoice]),
            'line_type' => 'installation_emi', 'description' => 'Installment', 'quantity' => 1, 'unit_rate' => $part->amount, 'line_total' => $part->amount,
            ...$line,
        ]);
    }

    /** Bills a part of an active agreement on an issued invoice of its own; gives that invoice. */
    public static function billInstallment(int $installmentId): int
    {
        $lineId = self::installmentLine($installmentId);
        $invoiceId = (int) DB::table('invoice_lines')->where('id', $lineId)->value('invoice_id');
        DB::table('installation_installments')->where('id', $installmentId)->update(['invoice_line_id' => $lineId]);
        self::moveInvoice($invoiceId, ['approved', 'issued']);
        DB::table('installation_installments')->where('id', $installmentId)->update(['status' => 'invoiced']);

        return $invoiceId;
    }

    /**
     * A guest link to the invoice (a new issued invoice when none is given):
     * one use, valid for a week, with a fresh token hash.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function guestLink(?int $invoiceId = null, array $overrides = []): int
    {
        return (int) DB::table('guest_access_links')->insertGetId([
            'invoice_id' => $invoiceId ?? self::issuedInvoice(),
            'token_hash' => hash('sha256', Str::random(40)),
            'expires_at' => now()->addWeek(),
            ...$overrides,
        ]);
    }

    /**
     * An inactive bKash sandbox payment gateway of a new organization (unless
     * the overrides name the scope).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function paymentGateway(array $overrides = []): int
    {
        $scope = array_key_exists('organization_id', $overrides) || array_key_exists('building_id', $overrides)
            ? [] : ['organization_id' => self::organization()];

        return (int) DB::table('organization_payment_gateways')->insertGetId([
            ...$scope,
            'provider' => 'bkash',
            'credentials_encrypted' => 'eyJpdiI6ImNyZWRlbnRpYWxzIn0=',
            ...$overrides,
        ]);
    }

    /**
     * An inactive generic SMS gateway of a new organization (unless the
     * overrides name the scope).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function smsGateway(array $overrides = []): int
    {
        $scope = array_key_exists('organization_id', $overrides) || array_key_exists('building_id', $overrides)
            ? [] : ['organization_id' => self::organization()];

        return (int) DB::table('organization_sms_gateways')->insertGetId([
            ...$scope,
            'provider' => 'sms_generic',
            'credentials_encrypted' => 'eyJpdiI6ImNyZWRlbnRpYWxzIn0=',
            ...$overrides,
        ]);
    }

    /**
     * A pipeline zone of the building (a new building when none is given)
     * with a fresh code.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function pipelineZone(?int $buildingId = null, array $overrides = []): int
    {
        return (int) DB::table('pipeline_zones')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'code' => 'Z-'.Str::random(6),
            'name' => 'Riser zone',
            ...$overrides,
        ]);
    }

    /**
     * A pending pipeline setup task of the building (a new building when none
     * is given).
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function setupTask(?int $buildingId = null, array $overrides = []): int
    {
        return (int) DB::table('building_setup_tasks')->insertGetId([
            'building_id' => $buildingId ?? self::building(),
            'setup_area_code' => 'pipeline',
            'title' => 'Lay the riser',
            ...$overrides,
        ]);
    }

    /**
     * A draft receipt of 1 000 m3 at 40 BDT bought under the vendor assignment
     * (a new one from 2026-01-01 of a new building when none is given), with
     * a fresh supply number.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function gasSupplyReceipt(?int $assignmentId = null, array $overrides = []): int
    {
        $assignment = DB::table('building_vendor_assignments')
            ->where('id', $assignmentId ?? self::vendorAssignment(self::building(), '2026-01-01'))
            ->first(['id', 'building_id', 'vendor_organization_id']);

        return (int) DB::table('gas_supply_receipts')->insertGetId([
            'building_id' => $assignment->building_id,
            'vendor_organization_id' => $assignment->vendor_organization_id,
            'building_vendor_assignment_id' => $assignment->id,
            'supply_no' => 'GS-'.Str::random(8),
            'upstream_supplier_name' => 'Titas Gas',
            'supply_date' => '2026-10-05',
            'quantity' => 1000,
            'unit_cost' => 40,
            'total_cost' => 40000,
            ...$overrides,
        ]);
    }

    /**
     * A draft trial license for one installation, valid through 2026, with a
     * fresh public id and license number.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function license(array $overrides = []): int
    {
        return (int) DB::table('licenses')->insertGetId([
            'public_id' => (string) Str::ulid(),
            'license_no' => 'LIC-'.Str::random(8),
            'licensee_name' => 'Test licensee',
            'edition' => 'trial',
            'valid_from' => '2026-01-01',
            'valid_until' => '2026-12-31',
            ...$overrides,
        ]);
    }

    /**
     * A trial license signed now with a new active signing key and moved to
     * issued.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function issuedLicense(array $overrides = []): int
    {
        $keyId = (int) DB::table('license_signing_keys')->insertGetId([
            'key_id' => 'k-'.Str::random(8),
            'public_key' => 'MCowBQYDK2VwAyEA'.Str::random(32),
            'valid_from' => now()->subDay(),
        ]);
        $id = self::license([
            'signing_key_id' => $keyId,
            'signed_payload' => '{"edition":"trial"}',
            'signature' => 'c2lnbmF0dXJl',
            'issued_at' => now(),
            ...$overrides,
        ]);
        DB::table('licenses')->where('id', $id)->update(['status' => 'issued']);

        return $id;
    }

    /**
     * An activation of the license (a new issued license when none is given)
     * on a new installation.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function licenseActivation(?int $licenseId = null, array $overrides = []): int
    {
        return (int) DB::table('license_activations')->insertGetId([
            'license_id' => $licenseId ?? self::issuedLicense(),
            'installation_id' => (string) Str::uuid(),
            'domain' => 'gas.example.test',
            'fingerprint_hash' => hash('sha256', Str::random(20)),
            ...$overrides,
        ]);
    }
}
