<?php

/**
 * Migration group 4, part 2: building access grants, building memberships and
 * building-scoped roles (design 02 §2, §15 and §16, V7.7); a grant takes its
 * placements with it (D71-2, V7.35).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * The owner's admin revokes the grant of the 'a grant that ends' world, under
 * row-level security, then the test login reads again.
 */
function endGrantAsOwnerAdmin(): void
{
    setDatabaseContext(['user_id' => test()->ownerAdminId, 'organization_id' => test()->ownerId]);
    useAppRole();
    DB::table('building_access_grants')->where('id', test()->grantId)->update(['status' => 'revoked']);
    DB::statement('RESET ROLE');
}

describe('lifecycle registration', function () {
    it('registers each table with the policies of the design', function (string $table, string $class, string $softDelete, string $hardDelete) {
        // Arrange: migration group 4 has run

        // Act
        $entity = DB::table('lifecycle_entities')->where('entity_name', $table)->first();

        // Assert
        expect([$entity->module, $entity->record_class, $entity->soft_delete_policy, $entity->hard_delete_policy])
            ->toBe(['tenancy', $class, $softDelete, $hardDelete]);
    })->with([
        ['building_access_grants', 'workflow', 'protected', 'forbidden'],
        ['building_memberships', 'workflow', 'protected', 'forbidden'],
        ['building_membership_roles', 'pivot', 'allowed', 'allowed'],
    ]);
});

describe('access grants', function () {
    it('refuse an unknown access role', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $vendorId, ['access_role' => 'owner']))
            ->toThrow(QueryException::class, 'ck_building_access_grants_access_role');
    });

    it('refuse an end before the start', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $vendorId, ['valid_from' => '2026-02-01', 'valid_to' => '2026-01-31']))
            ->toThrow(QueryException::class, 'ck_building_access_grants_valid_range');
    });

    it('refuse the building\'s own owner as grantee (D68-4)', function () {
        // Arrange
        $ownerId = TestRecords::organization();
        $buildingId = TestRecords::building($ownerId);

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $ownerId))
            ->toThrow(QueryException::class, 'ck_building_access_grants_other_grantee');
    });

    it('refuse an owner that is not the building tenant', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $vendorId, ['building_owner_organization_id' => TestRecords::organization()]))
            ->toThrow(QueryException::class, 'fk_access_grant_building_owner');
    });

    it('can never be deleted, only revoked', function () {
        // Arrange
        $grantId = TestRecords::accessGrant(TestRecords::building(), TestRecords::organization());

        // Act & Assert
        expect(fn () => DB::transaction(fn () => DB::table('building_access_grants')->where('id', $grantId)->delete()))
            ->toThrow(QueryException::class);
        expect(DB::table('building_access_grants')->where('id', $grantId)->value('is_deleted'))->toBeFalse();
    });
});

describe('a grant once given (D68-2)', function () {
    it('refuses an overlapping grant of the same building, grantee and role', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId, ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-10']);

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $vendorId, ['valid_from' => '2026-12-10']))
            ->toThrow(QueryException::class, 'ex_building_access_grants_no_overlap');
    });

    it('accepts the next grant from the day after the end', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId, ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-10']);

        // Act
        TestRecords::accessGrant($buildingId, $vendorId, ['valid_from' => '2026-12-11']);

        // Assert
        expect(DB::table('building_access_grants')->where('building_id', $buildingId)->count())->toBe(2);
    });

    it('accepts another role over the same days', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId);

        // Act
        TestRecords::accessGrant($buildingId, $vendorId, ['access_role' => 'auditor']);

        // Assert
        expect(DB::table('building_access_grants')->where('building_id', $buildingId)->count())->toBe(2);
    });

    it('accepts a new grant the day the last one was revoked', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        $grantId = TestRecords::accessGrant($buildingId, $vendorId);
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']);

        // Act
        TestRecords::accessGrant($buildingId, $vendorId);

        // Assert
        expect(DB::table('building_access_grants')->where('building_id', $buildingId)->pluck('status')->sort()->values()->all())
            ->toBe(['active', 'revoked']);
    });

    it('refuses an overlapping pending grant', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId, ['status' => 'pending']);

        // Act & Assert
        expect(fn () => TestRecords::accessGrant($buildingId, $vendorId))
            ->toThrow(QueryException::class, 'ex_building_access_grants_no_overlap');
    });

    it('moves a pending grant to active', function () {
        // Arrange
        $grantId = TestRecords::accessGrant(TestRecords::building(), TestRecords::organization(), ['status' => 'pending']);

        // Act
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'active']);

        // Assert
        expect(DB::table('building_access_grants')->where('id', $grantId)->value('status'))->toBe('active');
    });

    it('never comes back once final', function (string $final) {
        // Arrange
        $grantId = TestRecords::accessGrant(TestRecords::building(), TestRecords::organization());
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => $final]);

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'active']))
            ->toThrow(QueryException::class, "Status transition {$final} -> active is not allowed for building_access_grants");
    })->with(['revoked', 'expired']);

    it('is not written already final', function () {
        // Arrange
        $ownerId = TestRecords::organization();
        $buildingId = TestRecords::building($ownerId);
        $granteeId = TestRecords::organization();

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->insert([
            'building_id' => $buildingId, 'building_owner_organization_id' => $ownerId, 'grantee_organization_id' => $granteeId,
            'access_role' => 'gas_vendor', 'valid_from' => today()->toDateString(), 'status' => 'revoked',
        ]))
            ->toThrow(QueryException::class, 'Status "revoked" is not an initial status for building_access_grants');
    });

    it('keeps who, where, what and since when', function (string $column, Closure $value) {
        // Arrange
        $ownerId = TestRecords::organization();
        $grantId = TestRecords::accessGrant(TestRecords::building($ownerId), TestRecords::organization());
        $new = $value($ownerId);

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $grantId)->update([$column => $new]))
            ->toThrow(QueryException::class, "is active: {$column} can no longer change");
    })->with([
        'building' => ['building_id', fn (int $ownerId): int => TestRecords::building($ownerId)],
        'owner' => ['building_owner_organization_id', fn (int $ownerId): int => TestRecords::organization()],
        'grantee' => ['grantee_organization_id', fn (int $ownerId): int => TestRecords::organization()],
        'access role' => ['access_role', fn (int $ownerId): string => 'auditor'],
        'start' => ['valid_from', fn (int $ownerId): string => '2020-01-01'],
        'permissions' => ['permissions', fn (int $ownerId): string => '{"read": true}'],
    ]);

    it('lets its end change while active', function () {
        // Arrange
        $grantId = TestRecords::accessGrant(TestRecords::building(), TestRecords::organization());

        // Act
        DB::table('building_access_grants')->where('id', $grantId)->update(['valid_to' => '2099-12-31']);

        // Assert
        expect(DB::table('building_access_grants')->where('id', $grantId)->value('valid_to'))->toBe('2099-12-31');
    });

    it('keeps its end once revoked', function () {
        // Arrange
        $grantId = TestRecords::accessGrant(TestRecords::building(), TestRecords::organization());
        DB::table('building_access_grants')->where('id', $grantId)->update(['status' => 'revoked']);

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $grantId)->update(['valid_to' => '2099-12-31']))
            ->toThrow(QueryException::class, 'is revoked: valid_to can no longer change');
    });
});

describe('building memberships', function () {
    it('accept a member of the building tenant', function () {
        // Arrange
        $tenantId = TestRecords::organization();
        $buildingId = TestRecords::building($tenantId);

        // Act
        DB::table('building_memberships')->insert(['building_id' => $buildingId, 'organization_membership_id' => TestRecords::member($tenantId)]);

        // Assert
        expect(DB::table('building_memberships')->where('building_id', $buildingId)->count())->toBe(1);
    });

    it('accept a member of an organization with an active grant', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId);

        // Act
        DB::table('building_memberships')->insert(['building_id' => $buildingId, 'organization_membership_id' => TestRecords::member($vendorId)]);

        // Assert
        expect(DB::table('building_memberships')->where('building_id', $buildingId)->count())->toBe(1);
    });

    it('refuse a member of an organization without a grant', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $membershipId = TestRecords::member(TestRecords::organization());

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert(['building_id' => $buildingId, 'organization_membership_id' => $membershipId]))
            ->toThrow(QueryException::class, 'Organization has no active grant for this building');
    });

    it('refuse a member whose grant is not in force today', function (array $grant) {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId, $grant);
        $membershipId = TestRecords::member($vendorId);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert(['building_id' => $buildingId, 'organization_membership_id' => $membershipId]))
            ->toThrow(QueryException::class, 'Organization has no active grant for this building');
    })->with([
        'revoked' => fn () => ['status' => 'revoked'],
        'ended yesterday' => fn () => ['valid_from' => today()->subMonth()->toDateString(), 'valid_to' => today()->subDay()->toDateString()],
        'starting tomorrow' => fn () => ['valid_from' => today()->addDay()->toDateString()],
    ]);

    it('refuse an organization membership that is not active', function () {
        // Arrange
        $tenantId = TestRecords::organization();
        $buildingId = TestRecords::building($tenantId);
        $membershipId = TestRecords::member($tenantId);
        DB::table('organization_memberships')->where('id', $membershipId)->update(['status' => 'suspended']);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert(['building_id' => $buildingId, 'organization_membership_id' => $membershipId]))
            ->toThrow(QueryException::class, 'An active organization membership is required');
    });

    it('refuse the same member twice in one building', function () {
        // Arrange
        $tenantId = TestRecords::organization();
        $row = ['building_id' => TestRecords::building($tenantId), 'organization_membership_id' => TestRecords::member($tenantId)];
        DB::table('building_memberships')->insert($row);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert($row))
            ->toThrow(QueryException::class, 'building_memberships_building_id_organization_membership_id_uni');
    });

    it('refuse an end that is not after the start', function () {
        // Arrange
        $tenantId = TestRecords::organization();
        $row = [
            'building_id' => TestRecords::building($tenantId),
            'organization_membership_id' => TestRecords::member($tenantId),
            'valid_from' => '2026-01-01 09:00:00+06',
            'valid_to' => '2026-01-01 09:00:00+06',
        ];

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert($row))
            ->toThrow(QueryException::class, 'ck_building_memberships_valid_range');
    });
});

describe('ending a building membership (D69)', function () {
    beforeEach(function () {
        $this->tenantId = TestRecords::organization();
        $this->buildingId = TestRecords::building($this->tenantId);
        $this->membershipId = TestRecords::member($this->tenantId);
        $this->buildingMembershipId = TestRecords::buildingRole($this->membershipId, $this->buildingId, 'building.manager');
        DB::table('organization_memberships')->where('id', $this->membershipId)->update(['status' => 'suspended']);
    });

    it('works after the member was suspended', function () {
        // Act
        DB::table('building_memberships')->where('id', $this->buildingMembershipId)->update(['status' => 'revoked', 'valid_to' => DB::raw('clock_timestamp()')]);

        // Assert
        expect(DB::table('building_memberships')->where('id', $this->buildingMembershipId)->value('status'))->toBe('revoked');
    });

    it('does not keep the row active for a suspended member', function () {
        // Arrange
        DB::table('building_memberships')->where('id', $this->buildingMembershipId)->update(['status' => 'revoked']);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->where('id', $this->buildingMembershipId)->update(['status' => 'active']))
            ->toThrow(QueryException::class, 'An active organization membership is required');
    });

    it('does not move the row while ending it', function (string $column) {
        // Arrange
        $values = [
            'building_id' => TestRecords::building(),
            'organization_membership_id' => TestRecords::member(TestRecords::organization()),
        ];

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->where('id', $this->buildingMembershipId)->update(['status' => 'revoked', $column => $values[$column]]))
            ->toThrow(QueryException::class);
    })->with(['building_id', 'organization_membership_id']);
});

describe('a grant that ends (D71-2, V7.35)', function () {
    beforeEach(function () {
        $this->ownerId = TestRecords::organization();
        $this->buildingId = TestRecords::building($this->ownerId);
        $this->granteeId = TestRecords::organization();
        $this->grantId = TestRecords::accessGrant($this->buildingId, $this->granteeId);
        $this->granteeMembershipId = TestRecords::member($this->granteeId);
        $this->placementId = TestRecords::buildingRole($this->granteeMembershipId, $this->buildingId, 'building.manager');
        $this->ownerAdminId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($this->ownerId, $this->ownerAdminId), 'organization.admin');
    });

    it('ends the grantee\'s placements there when the owner\'s admin revokes it', function () {
        // Act
        endGrantAsOwnerAdmin();

        // Assert
        $placement = DB::table('building_memberships')->where('id', $this->placementId)->first();
        expect([$placement->status, $placement->valid_to !== null])->toBe(['revoked', true]);
    });

    it('ends them when the grant expires', function () {
        // Act
        DB::table('building_access_grants')->where('id', $this->grantId)->update(['status' => 'expired']);

        // Assert
        expect(DB::table('building_memberships')->where('id', $this->placementId)->value('status'))->toBe('revoked');
    });

    it('gives the old building roles nothing back through a new grant', function () {
        // Arrange
        endGrantAsOwnerAdmin();
        TestRecords::accessGrant($this->buildingId, $this->granteeId, ['access_role' => 'auditor']);
        $memberId = (int) DB::table('organization_memberships')->where('id', $this->granteeMembershipId)->value('user_id');
        setDatabaseContext(['user_id' => $memberId, 'organization_id' => $this->granteeId]);

        // Act
        $codes = array_map(fn ($row) => $row->code, DB::select('select app_current_user_permissions(?) as code', [$this->buildingId]));

        // Assert
        expect($codes)->not->toContain('building_membership.assign');
    });

    it('keeps them while another running grant covers the building', function () {
        // Arrange
        TestRecords::accessGrant($this->buildingId, $this->granteeId, ['access_role' => 'auditor']);

        // Act
        endGrantAsOwnerAdmin();

        // Assert
        expect(DB::table('building_memberships')->where('id', $this->placementId)->value('status'))->toBe('active');
    });

    it('leaves the grantee\'s placements in its other buildings', function () {
        // Arrange
        $otherPlacementId = TestRecords::buildingRole($this->granteeMembershipId, TestRecords::building($this->granteeId), 'building.manager');

        // Act
        endGrantAsOwnerAdmin();

        // Assert
        expect(DB::table('building_memberships')->where('id', $otherPlacementId)->value('status'))->toBe('active');
    });

    it('leaves the owner\'s own placements in the building', function () {
        // Arrange
        $ownPlacementId = TestRecords::buildingRole(TestRecords::member($this->ownerId), $this->buildingId, 'building.manager');

        // Act
        endGrantAsOwnerAdmin();

        // Assert
        expect(DB::table('building_memberships')->where('id', $ownPlacementId)->value('status'))->toBe('active');
    });

    it('keeps an end that has already passed', function () {
        // Arrange
        DB::table('building_memberships')->where('id', $this->placementId)->update([
            'valid_from' => DB::raw("now() - interval '2 hours'"), 'valid_to' => DB::raw("now() - interval '1 hour'"),
        ]);
        $end = DB::table('building_memberships')->where('id', $this->placementId)->value('valid_to');

        // Act
        endGrantAsOwnerAdmin();

        // Assert
        expect(DB::table('building_memberships')->where('id', $this->placementId)->value('valid_to'))->toBe($end);
    });
});

describe('building roles', function () {
    it('are given to a building membership', function () {
        // Arrange
        $buildingMembershipId = TestRecords::buildingMembership();
        $roleId = TestRecords::role('building');

        // Act
        DB::table('building_membership_roles')->insert(['building_membership_id' => $buildingMembershipId, 'role_id' => $roleId]);

        // Assert
        expect(DB::table('building_membership_roles')->where('building_membership_id', $buildingMembershipId)->pluck('role_id')->all())
            ->toBe([$roleId]);
    });

    it('refuse a platform or organization role', function (string $scope) {
        // Arrange
        $buildingMembershipId = TestRecords::buildingMembership();
        $roleId = TestRecords::role($scope);

        // Act & Assert
        expect(fn () => DB::table('building_membership_roles')->insert(['building_membership_id' => $buildingMembershipId, 'role_id' => $roleId]))
            ->toThrow(QueryException::class, 'building_membership_roles only accepts building-scoped roles');
    })->with(['platform', 'organization']);

    it('lose a role for good when it is taken away', function () {
        // Arrange
        $buildingMembershipId = TestRecords::buildingMembership();
        DB::table('building_membership_roles')->insert(['building_membership_id' => $buildingMembershipId, 'role_id' => TestRecords::role('building')]);

        // Act
        DB::table('building_membership_roles')->where('building_membership_id', $buildingMembershipId)->delete();

        // Assert
        expect(DB::table('building_membership_roles')->where('building_membership_id', $buildingMembershipId)->exists())->toBeFalse();
    });
});

describe('building access check', function () {
    it('lets the tenant organization into its own building', function () {
        // Arrange
        $tenantId = TestRecords::organization();
        $buildingId = TestRecords::building($tenantId);

        // Act
        $allowed = DB::scalar('select organization_can_access_building(?, ?)', [$tenantId, $buildingId]);

        // Assert
        expect($allowed)->toBeTrue();
    });

    it('lets in an organization whose grant is in force today', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId);

        // Act
        $allowed = DB::scalar('select organization_can_access_building(?, ?)', [$vendorId, $buildingId]);

        // Assert
        expect($allowed)->toBeTrue();
    });

    it('keeps out an organization without a grant', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $strangerId = TestRecords::organization();

        // Act
        $allowed = DB::scalar('select organization_can_access_building(?, ?)', [$strangerId, $buildingId]);

        // Assert
        expect($allowed)->toBeFalse();
    });

    it('keeps out an organization whose grant is not in force today', function (array $grant) {
        // Arrange
        $buildingId = TestRecords::building();
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $vendorId, $grant);

        // Act
        $allowed = DB::scalar('select organization_can_access_building(?, ?)', [$vendorId, $buildingId]);

        // Assert
        expect($allowed)->toBeFalse();
    })->with([
        'pending' => fn () => ['status' => 'pending'],
        'revoked' => fn () => ['status' => 'revoked'],
        'ended yesterday' => fn () => ['valid_from' => today()->subMonth()->toDateString(), 'valid_to' => today()->subDay()->toDateString()],
        'starting tomorrow' => fn () => ['valid_from' => today()->addDay()->toDateString()],
    ]);

    it('keeps out the grantee of another building', function () {
        // Arrange
        $vendorId = TestRecords::organization();
        TestRecords::accessGrant(TestRecords::building(), $vendorId);
        $otherBuildingId = TestRecords::building();

        // Act
        $allowed = DB::scalar('select organization_can_access_building(?, ?)', [$vendorId, $otherBuildingId]);

        // Assert
        expect($allowed)->toBeFalse();
    });
});

/**
 * A grant of an owner's building to a grantee, both named.
 *
 * @return array{owner: int, ownerPublicId: string, grantee: int, granteePublicId: string, grant: int}
 */
function namedGrant(): array
{
    $ownerId = TestRecords::organization(['name' => 'Lake View Owners']);
    $granteeId = TestRecords::organization(['name' => 'Northstar Gas Services']);

    return [
        'owner' => $ownerId,
        'ownerPublicId' => (string) DB::table('organizations')->where('id', $ownerId)->value('public_id'),
        'grantee' => $granteeId,
        'granteePublicId' => (string) DB::table('organizations')->where('id', $granteeId)->value('public_id'),
        'grant' => TestRecords::accessGrant(TestRecords::building($ownerId), $granteeId),
    ];
}

/**
 * @return list<array{public_id: string, name: string}>
 */
function grantPartner(int $grantId): array
{
    return array_map(fn (object $row): array => (array) $row, DB::select('select * from access_grant_partner(?)', [$grantId]));
}

describe('the other side of a grant (D67, V7.34)', function () {
    it('is the grantee for the owner, past row-level security', function () {
        // Arrange
        $world = namedGrant();
        setDatabaseContext(['user_id' => TestRecords::user(), 'organization_id' => $world['owner']]);
        useAppRole();

        // Act
        $partner = grantPartner($world['grant']);

        // Assert
        expect($partner)->toBe([[
            'public_id' => $world['granteePublicId'],
            'name' => 'Northstar Gas Services',
        ]]);
    });

    it('is the owner for the grantee', function () {
        // Arrange
        $world = namedGrant();
        setDatabaseContext(['user_id' => TestRecords::user(), 'organization_id' => $world['grantee']]);
        useAppRole();

        // Act
        $partner = grantPartner($world['grant']);

        // Assert
        expect($partner)->toBe([[
            'public_id' => $world['ownerPublicId'],
            'name' => 'Lake View Owners',
        ]]);
    });

    it('is nobody for a third organization', function () {
        // Arrange
        $world = namedGrant();
        setDatabaseContext(['user_id' => TestRecords::user(), 'organization_id' => TestRecords::organization()]);
        useAppRole();

        // Act
        $partner = grantPartner($world['grant']);

        // Assert
        expect($partner)->toBe([]);
    });

    it('is nobody without a user', function () {
        // Arrange
        $world = namedGrant();
        setDatabaseContext(['user_id' => '', 'organization_id' => $world['owner']]);
        useAppRole();

        // Act
        $partner = grantPartner($world['grant']);

        // Assert
        expect($partner)->toBe([]);
    });

    it('is nobody without an organization', function () {
        // Arrange
        $world = namedGrant();
        setDatabaseContext(['user_id' => TestRecords::user(), 'organization_id' => '']);
        useAppRole();

        // Act
        $partner = grantPartner($world['grant']);

        // Assert
        expect($partner)->toBe([]);
    });
});
