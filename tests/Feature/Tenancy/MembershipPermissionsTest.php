<?php

/**
 * Who may change who works where (owner decision D62-2, design V7.30): the
 * database refuses membership, role and building access writes unless the
 * context user holds the permission, whatever the application does.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * An organization with a building, an actor holding the given organization
 * roles, and another member.
 *
 * @return array{organization: int, building: int, actor: int, actorMembership: int, member: int, membership: int}
 */
function staffWorld(string ...$roles): array
{
    $organizationId = TestRecords::organization();
    $actorId = TestRecords::user();
    $actorMembershipId = TestRecords::membership($organizationId, $actorId);
    foreach ($roles as $role) {
        TestRecords::membershipRole($actorMembershipId, $role);
    }
    $memberId = TestRecords::user();

    return [
        'organization' => $organizationId,
        'building' => TestRecords::building($organizationId),
        'actor' => $actorId,
        'actorMembership' => $actorMembershipId,
        'member' => $memberId,
        'membership' => TestRecords::membership($organizationId, $memberId),
    ];
}

/**
 * @param  array{organization: int, actor: int}  $world
 */
function actInStaffWorld(array $world): void
{
    setDatabaseContext(['user_id' => $world['actor'], 'organization_id' => $world['organization']]);
    useAppRole();
}

describe('organization memberships', function () {
    it('are added by a holder of membership.invite', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        $newcomerId = TestRecords::user();
        actInStaffWorld($world);

        // Act
        DB::table('organization_memberships')->insert(['organization_id' => $world['organization'], 'user_id' => $newcomerId, 'status' => 'invited']);

        // Assert
        expect(DB::table('organization_memberships')->where('user_id', $newcomerId)->exists())->toBeTrue();
    });

    it('are not added by other members', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        $newcomerId = TestRecords::user();
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->insert(['organization_id' => $world['organization'], 'user_id' => $newcomerId, 'status' => 'invited']))
            ->toThrow(QueryException::class, 'organization_memberships new row: insert needs permission membership.invite');
    });

    it('are suspended by a holder of membership.update', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        actInStaffWorld($world);

        // Act
        DB::table('organization_memberships')->where('id', $world['membership'])->update(['status' => 'suspended']);

        // Assert
        expect(DB::table('organization_memberships')->where('id', $world['membership'])->value('status'))->toBe('suspended');
    });

    it('are not changed by other members', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->where('id', $world['membership'])->update(['status' => 'suspended']))
            ->toThrow(QueryException::class, "organization_memberships {$world['membership']}: update needs permission membership.update");
    });
});

describe('an invitation (D65-1)', function () {
    beforeEach(function () {
        $this->world = staffWorld('organization.admin');
        $this->inviteeId = TestRecords::user();
        $this->invitationId = (int) DB::table('organization_memberships')->insertGetId([
            'organization_id' => $this->world['organization'], 'user_id' => $this->inviteeId, 'status' => 'invited',
        ]);
    });

    it('is accepted by its own user without membership.update', function () {
        // Arrange
        setDatabaseContext(['user_id' => $this->inviteeId, 'organization_id' => $this->world['organization']]);
        useAppRole();

        // Act
        DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'active', 'joined_at' => now()]);

        // Assert
        expect(DB::table('organization_memberships')->where('id', $this->invitationId)->value('status'))->toBe('active');
    });

    it('is not accepted by an admin for the user', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'active']))
            ->toThrow(QueryException::class, "organization_memberships {$this->invitationId}: invited -> active only by its own user");
    });

    it('is not skipped through a suspension', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'suspended']))
            ->toThrow(QueryException::class, 'Status transition invited -> suspended is not allowed for organization_memberships');
    });

    it('is not skipped by adding the member as active', function () {
        // Arrange
        $newcomerId = TestRecords::user();
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->insert(['organization_id' => $this->world['organization'], 'user_id' => $newcomerId, 'status' => 'active']))
            ->toThrow(QueryException::class, 'organization_memberships new row: starts as invited, only its user moves it to active');
    });

    it('names its inviter from the request', function () {
        // Arrange
        $newcomerId = TestRecords::user();
        actInStaffWorld($this->world);

        // Act
        DB::table('organization_memberships')->insert(['organization_id' => $this->world['organization'], 'user_id' => $newcomerId, 'status' => 'invited']);

        // Assert
        expect(DB::table('organization_memberships')->where('user_id', $newcomerId)->value('invited_by'))->toBe($this->world['actor']);
    });

    it('is not recorded as someone else\'s', function () {
        // Arrange
        $newcomerId = TestRecords::user();
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->insert([
            'organization_id' => $this->world['organization'], 'user_id' => $newcomerId, 'status' => 'invited', 'invited_by' => $this->world['member'],
        ]))->toThrow(QueryException::class, 'invited_by must be the current user');
    });

    it('is revoked by a holder of membership.update', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act
        DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'revoked']);

        // Assert
        expect(DB::table('organization_memberships')->where('id', $this->invitationId)->value('status'))->toBe('revoked');
    });

    it('cannot be revived once revoked', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'revoked']);
        setDatabaseContext(['user_id' => $this->inviteeId, 'organization_id' => $this->world['organization']]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'active']))
            ->toThrow(QueryException::class, 'Status transition revoked -> active is not allowed for organization_memberships');
    });

    it('is sent again to a removed member (V7.33)', function () {
        // Arrange
        DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'revoked']);
        actInStaffWorld($this->world);

        // Act
        DB::table('organization_memberships')->where('id', $this->invitationId)->update(['status' => 'invited']);

        // Assert
        expect(DB::table('organization_memberships')->where('id', $this->invitationId)->value('status'))->toBe('invited');
    });
});

describe('organization roles', function () {
    it('are given by a holder of membership.assign_role', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        actInStaffWorld($world);

        // Act
        TestRecords::membershipRole($world['membership'], 'organization.vendor_staff');

        // Assert
        expect(DB::table('membership_roles')->where('membership_id', $world['membership'])->count())->toBe(1);
    });

    it('are taken by a holder of membership.assign_role', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        TestRecords::membershipRole($world['membership'], 'organization.vendor_staff');
        actInStaffWorld($world);

        // Act
        DB::table('membership_roles')->where('membership_id', $world['membership'])->delete();

        // Assert
        expect(DB::table('membership_roles')->where('membership_id', $world['membership'])->exists())->toBeFalse();
    });

    it('cannot be given to oneself without the permission', function (string $role) {
        // Arrange
        $world = staffWorld($role);
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => TestRecords::membershipRole($world['actorMembership'], 'organization.admin'))
            ->toThrow(QueryException::class, 'membership_roles new row: insert needs permission membership.assign_role');
    })->with(['organization.vendor_staff', 'organization.test_role']);

    it('cannot be taken without the permission', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        TestRecords::membershipRole($world['membership'], 'organization.admin');
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('membership_roles')->where('membership_id', $world['membership'])->delete())
            ->toThrow(QueryException::class, 'membership_roles row: delete needs permission membership.assign_role');
    });

    it('are given by platform staff switched into an organization with an admin (D82)', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        $staffId = TestRecords::user();
        DB::table('platform_user_roles')->insert(['user_id' => $staffId, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        setDatabaseContext(['user_id' => $staffId, 'organization_id' => $world['organization']]);
        useAppRole();

        // Act
        TestRecords::membershipRole($world['membership'], 'organization.admin');

        // Assert
        expect(DB::table('membership_roles')->where('membership_id', $world['membership'])->exists())->toBeTrue();
    });
});

describe('building memberships and roles', function () {
    it('are given by a building manager in their building', function () {
        // Arrange
        $world = staffWorld();
        TestRecords::buildingRole($world['actorMembership'], $world['building'], 'building.manager');
        actInStaffWorld($world);

        // Act
        TestRecords::buildingRole($world['membership'], $world['building'], 'building.caretaker');

        // Assert
        expect(DB::table('building_memberships')->where('organization_membership_id', $world['membership'])->exists())->toBeTrue();
    });

    it('are not given by a building manager in another building', function () {
        // Arrange
        $world = staffWorld();
        TestRecords::buildingRole($world['actorMembership'], $world['building'], 'building.manager');
        $otherBuildingId = TestRecords::building($world['organization']);
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => TestRecords::buildingRole($world['membership'], $otherBuildingId, 'building.caretaker'))
            ->toThrow(QueryException::class, 'building_memberships new row: insert needs permission building_membership.assign');
    });

    it('do not get a role from a caretaker', function () {
        // Arrange
        $world = staffWorld();
        $buildingMembershipId = TestRecords::buildingRole($world['actorMembership'], $world['building'], 'building.caretaker');
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('building_membership_roles')->insert([
            'building_membership_id' => $buildingMembershipId, 'role_id' => TestRecords::roleId('building.manager'),
        ]))->toThrow(QueryException::class, 'building_membership_roles new row: insert needs permission building_membership.assign');
    });

    it('lose a role only by a holder of the permission', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        $buildingMembershipId = TestRecords::buildingRole($world['membership'], $world['building'], 'building.manager');
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('building_membership_roles')->where('building_membership_id', $buildingMembershipId)->delete())
            ->toThrow(QueryException::class, 'building_membership_roles row: delete needs permission building_membership.assign');
    });
});

describe('building access grants', function () {
    it('are given by a holder of building_access.grant', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        $vendorId = TestRecords::organization();
        actInStaffWorld($world);

        // Act
        $grantId = TestRecords::accessGrant($world['building'], $vendorId);

        // Assert
        expect(DB::table('building_access_grants')->where('id', $grantId)->exists())->toBeTrue();
    });

    it('are not given by other members', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        $vendorId = TestRecords::organization();
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($world['building'], $vendorId))
            ->toThrow(QueryException::class, 'building_access_grants new row: insert needs permission building_access.grant');
    });

    it('are ended by a holder of building_access.revoke', function () {
        // Arrange
        $world = staffWorld('organization.admin');
        $grantId = TestRecords::accessGrant($world['building'], TestRecords::organization());
        actInStaffWorld($world);

        // Act
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']);

        // Assert
        expect(DB::table('building_access_grants')->where('id', $grantId)->value('status'))->toBe('revoked');
    });

    it('are not ended by other members', function () {
        // Arrange
        $world = staffWorld('organization.vendor_staff');
        $grantId = TestRecords::accessGrant($world['building'], TestRecords::organization());
        actInStaffWorld($world);

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']))
            ->toThrow(QueryException::class, "building_access_grants {$grantId}: update needs permission building_access.revoke");
    });
});

describe('who granted (D68-3)', function () {
    beforeEach(function () {
        $this->world = staffWorld('organization.admin');
        $this->granteeId = TestRecords::organization();
    });

    it('names the grantor of an access grant from the request', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act
        DB::table('building_access_grants')->insert([
            'building_id' => $this->world['building'], 'building_owner_organization_id' => $this->world['organization'],
            'grantee_organization_id' => $this->granteeId, 'access_role' => 'gas_vendor', 'valid_from' => today()->toDateString(),
        ]);

        // Assert
        expect(DB::table('building_access_grants')->where('grantee_organization_id', $this->granteeId)->value('granted_by'))->toBe($this->world['actor']);
    });

    it('does not record an access grant as someone else\'s', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->insert([
            'building_id' => $this->world['building'], 'building_owner_organization_id' => $this->world['organization'],
            'grantee_organization_id' => $this->granteeId, 'access_role' => 'gas_vendor', 'valid_from' => today()->toDateString(),
            'granted_by' => $this->world['member'],
        ]))->toThrow(QueryException::class, 'granted_by must be the current user');
    });

    it('names the grantor of a building membership from the request', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act
        DB::table('building_memberships')->insert(['building_id' => $this->world['building'], 'organization_membership_id' => $this->world['membership']]);

        // Assert
        expect(DB::table('building_memberships')->where('organization_membership_id', $this->world['membership'])->value('granted_by'))->toBe($this->world['actor']);
    });

    it('does not record a building membership as someone else\'s', function () {
        // Arrange
        actInStaffWorld($this->world);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert([
            'building_id' => $this->world['building'], 'organization_membership_id' => $this->world['membership'], 'granted_by' => $this->world['member'],
        ]))->toThrow(QueryException::class, 'granted_by must be the current user');
    });
});
