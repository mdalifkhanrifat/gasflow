<?php

/**
 * What the platform changed in an organization's own records (owner decision
 * D79, design V7.43): platform_written_changes(), asked by the runtime role
 * as the app does.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->subscriptionId = TestRecords::buildingSubscription(['building_id' => TestRecords::building($this->organizationId)]);
});

/**
 * The runtime role as a new member with the given role, in its organization.
 */
function askPlatformChangesAs(int $organizationId, string $role = 'organization.admin'): void
{
    $user = User::factory()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);
    setDatabaseContext(['user_id' => $user->id, 'organization_id' => $organizationId]);
    useAppRole();
}

function platformChanges(string $entity, int|string $key): array
{
    return DB::select('select * from platform_written_changes(?, ?)', [$entity, (string) $key]);
}

describe('the platform changes lookup', function () {
    it('gives the owner its subscription\'s changes without the first values', function () {
        // Arrange
        askPlatformChangesAs($this->organizationId);

        // Act
        $first = platformChanges('building_subscriptions', $this->subscriptionId)[0] ?? null;

        // Assert
        expect([$first?->operation, $first?->old_values, $first?->new_values])->toBe(['insert', null, null]);
    });

    it('gives nothing to another organization', function () {
        // Arrange
        askPlatformChangesAs(TestRecords::organization());

        // Act
        $changes = platformChanges('building_subscriptions', $this->subscriptionId);

        // Assert
        expect($changes)->toBe([]);
    });

    it('gives nothing without subscription.view', function () {
        // Arrange
        askPlatformChangesAs($this->organizationId, 'organization.vendor_staff');

        // Act
        $changes = platformChanges('building_subscriptions', $this->subscriptionId);

        // Assert
        expect($changes)->toBe([]);
    });

    it('gives nothing of another kind of record', function (string $entity, string $key) {
        // Arrange
        askPlatformChangesAs($this->organizationId);

        // Act
        $changes = platformChanges($entity, $key);

        // Assert
        expect($changes)->toBe([]);
    })->with(['plan version' => ['plan_versions', '1'], 'composite key' => ['membership_roles', '1:2']]);
});
