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
