<?php

/**
 * Migration group 15: row-level security (design 02 §15 / 02b, owner decision
 * D52, design V7.25). The suite logs in as gasflow_test (BYPASSRLS) to arrange
 * rows; every test of a policy switches to gasflow_app with useAppRole().
 */

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\RowLevelSecurity;
use Tests\Support\TenantWorld;
use Tests\Support\TestRecords;

/**
 * The keys (md5 of the row) of every row of the table the current role sees.
 *
 * @return list<string>
 */
function visibleRowKeys(string $table): array
{
    return array_column(DB::select("select md5(t::text) as k from {$table} t"), 'k');
}

/**
 * Every row of every table under row-level security, by table.
 *
 * @return array<string, list<string>>
 */
function rowKeysByTable(): array
{
    return collect(RowLevelSecurity::policies())->keys()
        ->mapWithKeys(fn (string $table) => [$table => visibleRowKeys($table)])->all();
}

/**
 * Two organizations, each with a row in every table under row-level security:
 * the rows written while building each one are its own.
 *
 * @return array{0: TenantWorld, 1: array<string, list<string>>, 2: TenantWorld, 3: array<string, list<string>>}
 */
function twoTenantWorlds(): array
{
    $first = TenantWorld::create();
    $beforeFirst = rowKeysByTable();
    $first->fill();
    $afterFirst = rowKeysByTable();
    $second = TenantWorld::create();
    $beforeSecond = rowKeysByTable();
    $second->fill();
    $afterSecond = rowKeysByTable();
    setDatabaseContext(['organization_id' => '', 'user_id' => '']);

    $firstRows = collect($afterFirst)->map(fn ($keys, $table) => array_values(array_diff($keys, $beforeFirst[$table])))->all();
    $secondRows = collect($afterSecond)->map(fn ($keys, $table) => array_values(array_diff($keys, $beforeSecond[$table])))->all();

    return [$first, $firstRows, $second, $secondRows];
}

/**
 * The runtime role inside the tenant's context (organization and user).
 */
function actAsTenant(?TenantWorld $tenant): void
{
    setDatabaseContext(['organization_id' => $tenant?->organizationId ?? '', 'user_id' => $tenant?->userId ?? '']);
    useAppRole();
}

/** A new organization admin, so the permission rules (V7.44) pass and the policies decide. */
function actAsAdminOf(int $organizationId): void
{
    $userId = TestRecords::user();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $userId), 'organization.admin');
    setDatabaseContext(['organization_id' => $organizationId, 'user_id' => $userId]);
    useAppRole();
}

describe('the policies', function () {
    it('force row-level security on the table, for its owner too', function (string $table) {
        // Act
        $security = DB::selectOne(
            'select relrowsecurity as enabled, relforcerowsecurity as forced from pg_class where oid = ?::regclass',
            [$table],
        );

        // Assert
        expect($security->enabled)->toBeTrue()
            ->and($security->forced)->toBeTrue();
    })->with(array_keys(RowLevelSecurity::allPolicies()));

    it('give the table exactly its policy, for every command', function (string $table, string $policy) {
        // Act
        $policies = DB::table('pg_policies')
            ->where('schemaname', 'public')
            ->where('tablename', $table)
            ->get(['policyname', 'cmd', 'permissive']);

        // Assert
        expect($policies->pluck('policyname')->all())->toBe([$policy])
            ->and($policies->first()->cmd)->toBe('ALL')
            ->and($policies->first()->permissive)->toBe('PERMISSIVE');
    })->with(fn () => collect(RowLevelSecurity::allPolicies())->map(fn ($policy, $table) => [$table, $policy])->values()->all());
});

describe('the tables', function () {
    it('are exactly the design\'s, the ones D52 and D59 added, the plan catalogue (D75) and the licences (V7.85)', function () {
        // Act
        $tables = DB::table('pg_class')
            ->whereRaw("relnamespace = 'public'::regnamespace and relrowsecurity")
            ->orderBy('relname')
            ->pluck('relname');

        // Assert
        expect($tables->all())->toBe(array_keys(RowLevelSecurity::allPolicies()));
    });
});

describe('two tenants', function () {
    beforeEach(function () {
        [$this->first, $this->firstRows, $this->second, $this->secondRows] = twoTenantWorlds();
    });

    it('each have rows in every table under row-level security', function () {
        // Act
        $empty = collect(RowLevelSecurity::policies())->keys()
            ->filter(fn (string $table) => $this->firstRows[$table] === [] || $this->secondRows[$table] === [])
            ->values();

        // Assert
        expect($empty->all())->toBe([]);
    });

    it('see their own rows in every table', function () {
        // Arrange
        actAsTenant($this->first);

        // Act
        $missing = collect(RowLevelSecurity::policies())->keys()
            ->filter(fn (string $table) => array_intersect($this->firstRows[$table], visibleRowKeys($table)) === [])
            ->values();

        // Assert
        expect($missing->all())->toBe([]);
    });

    it('see none of the other tenant\'s rows in any table', function (int $viewer) {
        // Arrange
        [$tenant, $others] = $viewer === 1 ? [$this->first, $this->secondRows] : [$this->second, $this->firstRows];
        actAsTenant($tenant);

        // Act
        $leaks = collect(RowLevelSecurity::policies())->keys()
            ->filter(fn (string $table) => array_intersect($others[$table], visibleRowKeys($table)) !== [])
            ->values();

        // Assert
        expect($leaks->all())->toBe([]);
    })->with([1, 2]);

    it('see nothing of either without a context', function () {
        // Arrange
        actAsTenant(null);

        // Act
        $leaks = collect(RowLevelSecurity::policies())->keys()
            ->filter(fn (string $table) => array_intersect([...$this->firstRows[$table], ...$this->secondRows[$table]], visibleRowKeys($table)) !== [])
            ->values();

        // Assert
        expect($leaks->all())->toBe([]);
    });

    it('change or delete none of the other tenant\'s rows', function (string $command) {
        // Arrange
        actAsTenant($this->first);
        $tables = collect(RowLevelSecurity::policies())->keys()
            ->filter(fn (string $table) => DB::scalar("select has_table_privilege(?::regclass, '{$command}')", [$table]));

        // Act
        $touched = $tables->filter(function (string $table) use ($command) {
            $keys = '{'.implode(',', $this->secondRows[$table]).'}';
            $column = DB::scalar(<<<'SQL'
                select attname from pg_attribute
                where attrelid = ?::regclass and attnum > 0 and not attisdropped and attidentity = '' and attgenerated = ''
                order by attnum limit 1
                SQL, [$table]);
            $sql = $command === 'UPDATE'
                ? "update {$table} t set {$column} = {$column} where md5(t::text) = any(?::text[])"
                : "delete from {$table} t where md5(t::text) = any(?::text[])";

            return DB::affectingStatement($sql, [$keys]) > 0;
        })->values();

        // Assert
        expect($tables)->not->toBeEmpty()
            ->and($touched->all())->toBe([]);
    })->with(['UPDATE', 'DELETE']);
});

describe('writing as a tenant', function () {
    beforeEach(function () {
        $this->own = TestRecords::organization();
        $this->other = TestRecords::organization();
        $this->ownBuilding = TestRecords::building($this->own);
        $this->otherBuilding = TestRecords::building($this->other);
        $this->otherMeter = TestRecords::meter($this->otherBuilding);
        $this->otherEvent = (int) DB::table('integration_outbox')->insertGetId([
            'organization_id' => $this->other, 'event_uuid' => (string) Str::uuid(), 'aggregate_type' => 'invoice', 'aggregate_id' => 1, 'event_type' => 'issued', 'payload' => '{}',
        ]);
        actAsAdminOf($this->own);
    });

    it('writes rows of its own organization and building', function () {
        // Act
        $customerId = TestRecords::customer($this->own);
        $flatId = TestRecords::flat($this->ownBuilding);

        // Assert
        expect(DB::table('customers')->where('id', $customerId)->exists())->toBeTrue()
            ->and(DB::table('flats')->where('id', $flatId)->exists())->toBeTrue();
    });

    // Plain inserts: with RETURNING the visibility check (USING) would refuse
    // the row first, and the write check (WITH CHECK) would go untested.
    it('cannot write a row of another organization, building or parent', function (string $table, Closure $write) {
        // Act & Assert
        expect(fn () => $write($this))
            ->toThrow(QueryException::class, "new row violates row-level security policy for table \"{$table}\"");
    })->with([
        'organization scope' => ['customers', fn ($test) => DB::table('customers')->insert([
            'public_id' => strtolower((string) Str::ulid()), 'tenant_organization_id' => $test->other,
            'customer_code' => 'C-OTHER', 'full_name' => 'Rahima Begum',
        ])],
        // Metering writes are guarded before row-level security since V7.52, so its tables no longer show the policies here.
        // So are billing schedules since V7.61 and invoices with their lines since V7.62, credit notes and disputes since V7.64.
        'building scope' => ['portal_access_policies', fn ($test) => DB::table('portal_access_policies')->insert(['building_id' => $test->otherBuilding])],
        // Nor do payments and refunds since V7.71, nor guest links since V7.78.
        'parent scope' => ['integration_delivery_attempts', fn ($test) => DB::table('integration_delivery_attempts')->insert([
            'outbox_id' => $test->otherEvent, 'provider_code' => 'sms_generic', 'status' => 'failed',
        ])],
    ]);

    it('sees a building of another organization only through an active access grant', function () {
        // Arrange: the grant is arranged as the test role, then back to the app role
        DB::statement('RESET ROLE');
        TestRecords::accessGrant($this->otherBuilding, $this->own);
        useAppRole();

        // Act
        $visible = DB::table('buildings')->whereIn('id', [$this->ownBuilding, $this->otherBuilding])->pluck('id')->sort()->values();

        // Assert
        expect($visible->all())->toBe([$this->ownBuilding, $this->otherBuilding]);
    });
});

describe('integrity checks under row-level security', function () {
    // The probe of 2026-11-20: a check that reads another table must see the
    // other tenant's row, though the caller cannot (a foreign key ignores RLS).
    beforeEach(function () {
        $this->own = TestRecords::organization();
        $this->ownBuilding = TestRecords::building($this->own);
        TestRecords::buildingSubscription([
            'building_id' => $this->ownBuilding, 'plan_version_id' => TestRecords::activePlanVersion(null, '2026-01-01', ['module.system_setup']),
        ]);
        $this->other = TestRecords::organization();
        $this->otherCustomer = TestRecords::customer($this->other);
        $this->otherUser = TestRecords::user();
        TestRecords::membership($this->other, $this->otherUser);
        actAsAdminOf($this->own);
    });

    it('refuse a notification of its building to another tenant\'s customer', function () {
        // Act & Assert
        expect(fn () => DB::table('notifications')->insert([
            'building_id' => $this->ownBuilding, 'customer_id' => $this->otherCustomer,
            'channel' => 'sms', 'event_code' => 'invoice.issued', 'message' => 'Your bill is ready',
        ]))->toThrow(QueryException::class, "Customer {$this->otherCustomer} is not a customer of this notification's organization or building");
    });

    it('refuse an occupancy of its flat by another tenant\'s customer', function () {
        // Arrange
        $flatId = TestRecords::flat($this->ownBuilding);

        // Act & Assert
        expect(fn () => TestRecords::occupancy($flatId, '2026-01-01', ['customer_id' => $this->otherCustomer]))
            ->toThrow(QueryException::class, "customers {$this->otherCustomer} belongs to organization {$this->other}");
    });

    it('refuse a setup task of its building for another tenant\'s user', function () {
        // Act & Assert
        expect(fn () => TestRecords::setupTask($this->ownBuilding, ['assigned_user_id' => $this->otherUser]))
            ->toThrow(QueryException::class, 'is not a member of an organization with access to building');
    });
});

describe('organization memberships (D52)', function () {
    beforeEach(function () {
        $this->home = TestRecords::organization();
        $this->other = TestRecords::organization();
        $this->userId = TestRecords::user();
        $this->membershipId = TestRecords::membership($this->home, $this->userId);
    });

    it('are visible to their organization', function () {
        // Arrange
        setDatabaseContext(['organization_id' => $this->home]);
        useAppRole();

        // Act
        $visible = DB::table('organization_memberships')->where('id', $this->membershipId)->exists();

        // Assert
        expect($visible)->toBeTrue();
    });

    it('are visible to their own user in another organization', function () {
        // Arrange
        setDatabaseContext(['organization_id' => $this->other, 'user_id' => $this->userId]);
        useAppRole();

        // Act
        $visible = DB::table('organization_memberships')->where('id', $this->membershipId)->exists();

        // Assert
        expect($visible)->toBeTrue();
    });

    it('are hidden from another organization', function () {
        // Arrange
        setDatabaseContext(['organization_id' => $this->other, 'user_id' => TestRecords::user()]);
        useAppRole();

        // Act
        $visible = DB::table('organization_memberships')->where('id', $this->membershipId)->exists();

        // Assert
        expect($visible)->toBeFalse();
    });

    it('are written only by their organization, not by their user elsewhere', function () {
        // Arrange: an admin elsewhere, so the permission rule lets the write reach the policy
        TestRecords::membershipRole(TestRecords::membership($this->other, $this->userId), 'organization.admin');
        setDatabaseContext(['organization_id' => $this->other, 'user_id' => $this->userId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('organization_memberships')->insert(['organization_id' => $this->home, 'user_id' => $this->userId, 'status' => 'invited']))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "organization_memberships"');
    });

    it('get roles only from their organization, not from their user elsewhere', function () {
        // Arrange: an admin elsewhere, so the permission rule lets the write reach the policy
        $roleId = TestRecords::role('organization');
        TestRecords::membershipRole(TestRecords::membership($this->other, $this->userId), 'organization.admin');
        setDatabaseContext(['organization_id' => $this->other, 'user_id' => $this->userId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('membership_roles')->insert(['membership_id' => $this->membershipId, 'role_id' => $roleId]))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "membership_roles"');
    });
});

describe('building membership roles (D52)', function () {
    beforeEach(function () {
        $this->buildingMembershipId = TestRecords::buildingMembership();
        $this->membership = DB::table('building_memberships')
            ->join('organization_memberships', 'organization_memberships.id', '=', 'building_memberships.organization_membership_id')
            ->where('building_memberships.id', $this->buildingMembershipId)
            ->first(['organization_memberships.organization_id', 'organization_memberships.user_id']);
        $this->roleId = TestRecords::role('building');
    });

    it('are written by the organization of the membership', function () {
        // Arrange
        $adminId = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($this->membership->organization_id, $adminId), 'organization.admin');
        setDatabaseContext(['organization_id' => $this->membership->organization_id, 'user_id' => $adminId]);
        useAppRole();

        // Act
        DB::table('building_membership_roles')->insert(['building_membership_id' => $this->buildingMembershipId, 'role_id' => $this->roleId]);

        // Assert
        expect(DB::table('building_membership_roles')->where('building_membership_id', $this->buildingMembershipId)->count())->toBe(1);
    });

    it('are refused to the member\'s own user working for an organization that only sees the building', function () {
        // Arrange
        $buildingId = DB::table('building_memberships')->where('id', $this->buildingMembershipId)->value('building_id');
        $grantee = TestRecords::organization();
        TestRecords::accessGrant($buildingId, $grantee);
        TestRecords::membershipRole(TestRecords::membership($grantee, $this->membership->user_id), 'organization.admin');
        setDatabaseContext(['organization_id' => $grantee, 'user_id' => $this->membership->user_id]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('building_membership_roles')->insert(['building_membership_id' => $this->buildingMembershipId, 'role_id' => $this->roleId]))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "building_membership_roles"');
    });
});

describe('user devices (D52)', function () {
    beforeEach(function () {
        $this->userId = TestRecords::user();
        $this->deviceId = TestRecords::userDevice($this->userId);
    });

    it('are visible to their own user', function () {
        // Arrange
        setDatabaseContext(['user_id' => $this->userId]);
        useAppRole();

        // Act
        $visible = DB::table('user_devices')->where('id', $this->deviceId)->exists();

        // Assert
        expect($visible)->toBeTrue();
    });

    it('are hidden from another user of the same organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        TestRecords::membership($organizationId, $this->userId);
        setDatabaseContext(['organization_id' => $organizationId, 'user_id' => TestRecords::user()]);
        useAppRole();

        // Act
        $visible = DB::table('user_devices')->where('id', $this->deviceId)->exists();

        // Assert
        expect($visible)->toBeFalse();
    });

    it('cannot be registered for another user', function () {
        // Arrange
        setDatabaseContext(['user_id' => TestRecords::user()]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('user_devices')->insert([
            'user_id' => $this->userId, 'device_uuid' => (string) Str::uuid(), 'client_type' => 'pwa', 'platform' => 'android',
        ]))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "user_devices"');
    });
});

/**
 * The runtime role as this user, inside this organization (or none).
 */
function actAs(?int $userId, ?int $organizationId = null): void
{
    setDatabaseContext(['organization_id' => $organizationId ?? '', 'user_id' => $userId ?? '']);
    useAppRole();
}

describe('users (D59)', function () {
    beforeEach(function () {
        $this->organization = TestRecords::organization();
        $this->admin = TestRecords::user();
        $this->colleague = TestRecords::user();
        $this->stranger = TestRecords::user();
        TestRecords::membershipRole(TestRecords::membership($this->organization, $this->admin), 'organization.admin');
        TestRecords::membership($this->organization, $this->colleague);
        TestRecords::membership(TestRecords::organization(), $this->stranger);
    });

    it('see only their own row without an organization context', function () {
        // Arrange
        actAs($this->admin);

        // Act
        $visible = DB::table('users')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$this->admin]);
    });

    it('see the members of the context organization and nobody else', function () {
        // Arrange
        actAs($this->admin, $this->organization);

        // Act
        $visible = DB::table('users')->orderBy('id')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$this->admin, $this->colleague]);
    });

    it('change their own row without an organization context', function () {
        // Arrange
        actAs($this->admin);

        // Act
        $changed = DB::table('users')->where('id', $this->admin)->update(['name' => 'Rahim Uddin']);

        // Assert
        expect($changed)->toBe(1);
    });

    it('change no other member of the context organization (D65)', function () {
        // Arrange
        actAs($this->admin, $this->organization);

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $this->colleague)->update(['password' => 'taken-over']))
            ->toThrow(QueryException::class, "users {$this->colleague}: update only by its own user (user {$this->admin})");
    });

    it('change nobody of another organization', function () {
        // Arrange
        actAs($this->admin, $this->organization);

        // Act
        $changed = DB::table('users')->where('id', $this->stranger)->update(['name' => 'Taken over']);

        // Assert
        expect($changed)->toBe(0);
    });

    it('invite a user in an organization context and see it before its membership', function () {
        // Arrange
        actAs($this->admin, $this->organization);

        // Act
        $invited = User::factory()->invited()->create();

        // Assert
        expect(DB::table('users')->where('id', $invited->id)->exists())->toBeTrue();
    });

    it('cannot be created by a member without membership.invite (D65)', function () {
        // Arrange
        actAs($this->colleague, $this->organization);

        // Act & Assert
        expect(fn () => User::factory()->invited()->create())
            ->toThrow(QueryException::class, "users new row: insert needs permission membership.invite (user {$this->colleague})");
    });

    it('cannot create a user without an organization context', function () {
        // Arrange
        actAs($this->admin);

        // Act & Assert
        expect(fn () => User::factory()->create())
            ->toThrow(QueryException::class, "users new row: insert needs permission membership.invite (user {$this->admin})");
    });

    it('cannot be created without anyone signed in', function () {
        // Arrange
        actAs(null, $this->organization);

        // Act & Assert
        expect(fn () => User::factory()->create())
            ->toThrow(QueryException::class, 'users new row: insert needs permission membership.invite (user none)');
    });

    it('are not created by a platform super admin without an organization context (staff accounts: Phase 5)', function () {
        // Arrange
        actAs(fixturePlatformAdminId());

        // Act & Assert
        expect(fn () => User::factory()->create())
            ->toThrow(QueryException::class, 'users new row: insert needs permission membership.invite');
    });
});

describe('organizations (D59)', function () {
    beforeEach(function () {
        $this->organization = TestRecords::organization();
        $this->partner = TestRecords::organization();
        $this->other = TestRecords::organization();
        $this->user = TestRecords::user();
        TestRecords::membership($this->organization, $this->user);
        TestRecords::membership($this->partner, $this->user);
    });

    it('are visible as the context organization and where the user is a member', function () {
        // Arrange
        actAs($this->user, $this->organization);

        // Act
        $visible = DB::table('organizations')->orderBy('id')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$this->organization, $this->partner]);
    });

    it('are visible to an invited member (D61)', function () {
        // Arrange
        $invitingId = TestRecords::organization();
        TestRecords::membership($invitingId, $this->user, 'invited');
        actAs($this->user);

        // Act
        $visible = DB::table('organizations')->orderBy('id')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$this->organization, $this->partner, $invitingId]);
    });

    it('are hidden from a suspended or revoked member (D61)', function (string $status) {
        // Arrange
        DB::table('organization_memberships')->where(['organization_id' => $this->partner, 'user_id' => $this->user])->update(['status' => $status]);
        actAs($this->user);

        // Act
        $visible = DB::table('organizations')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$this->organization]);
    })->with(['suspended', 'revoked']);

    it('are hidden without a context', function () {
        // Arrange
        actAs(null);

        // Act
        $visible = DB::table('organizations')->pluck('id')->all();

        // Assert
        expect($visible)->toBe([]);
    });

    it('change as the context organization', function () {
        // Arrange
        actAs($this->user, $this->organization);

        // Act
        $changed = DB::table('organizations')->where('id', $this->organization)->update(['name' => 'Northstar Gas Ltd']);

        // Assert
        expect($changed)->toBe(1);
    });

    it('do not change as another organization the user belongs to', function () {
        // Arrange
        actAs($this->user, $this->organization);

        // Act & Assert
        expect(fn () => DB::table('organizations')->where('id', $this->partner)->update(['name' => 'Taken over']))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "organizations"');
    });

    it('cannot be created by an organization user', function () {
        // Arrange
        actAs($this->user, $this->organization);

        // Act & Assert
        expect(fn () => TestRecords::organization())
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "organizations"');
    });

    it('are created by a platform super admin, who then sees the new one', function () {
        // Arrange
        actAs(fixturePlatformAdminId());

        // Act
        $created = TestRecords::organization();

        // Assert
        expect(DB::table('organizations')->pluck('id')->all())->toBe([$created]);
    });
});

describe('platform user roles (D59)', function () {
    beforeEach(function () {
        $this->user = TestRecords::user();
        $this->stranger = TestRecords::user();
        DB::table('platform_user_roles')->insert([
            ['user_id' => $this->user, 'role_id' => TestRecords::role('platform')],
            ['user_id' => $this->stranger, 'role_id' => TestRecords::role('platform')],
        ]);
    });

    it('are visible to their own user only', function () {
        // Arrange
        actAs($this->user);

        // Act
        $visible = DB::table('platform_user_roles')->pluck('user_id')->all();

        // Assert
        expect($visible)->toBe([$this->user]);
    });

    it('are all visible to a platform super admin', function () {
        // Arrange
        actAs(fixturePlatformAdminId());

        // Act
        $visible = DB::table('platform_user_roles')->pluck('user_id')->all();

        // Assert
        expect($visible)->toContain($this->user, $this->stranger, fixturePlatformAdminId());
    });

    it('cannot be granted by their own user', function () {
        // Arrange
        $roleId = TestRecords::role('platform');
        actAs($this->user);

        // Act & Assert
        expect(fn () => DB::table('platform_user_roles')->insert(['user_id' => $this->user, 'role_id' => $roleId]))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "platform_user_roles"');
    });

    it('are granted by a platform super admin', function () {
        // Arrange
        $roleId = (int) DB::table('roles')->where('code', 'platform.super_admin')->value('id');
        actAs(fixturePlatformAdminId());

        // Act
        DB::table('platform_user_roles')->insert(['user_id' => $this->stranger, 'role_id' => $roleId]);

        // Assert
        expect(DB::table('platform_user_roles')->where(['user_id' => $this->stranger, 'role_id' => $roleId])->exists())->toBeTrue();
    });
});

/**
 * An owner's building with its manager, and a grantee working in it under a
 * grant with its own staff there; both admins hold building_membership.assign.
 *
 * @return array<string, int>
 */
function sharedBuilding(): array
{
    $ownerId = TestRecords::organization();
    $granteeId = TestRecords::organization();
    $buildingId = TestRecords::building($ownerId);
    TestRecords::accessGrant($buildingId, $granteeId);
    $ownerAdminId = TestRecords::user();
    TestRecords::membershipRole(TestRecords::membership($ownerId, $ownerAdminId), 'organization.admin');
    $granteeAdminId = TestRecords::user();
    TestRecords::membershipRole(TestRecords::membership($granteeId, $granteeAdminId), 'organization.admin');

    return [
        'owner' => $ownerId,
        'grantee' => $granteeId,
        'building' => $buildingId,
        'ownerAdmin' => $ownerAdminId,
        'granteeAdmin' => $granteeAdminId,
        'ownerStaff' => TestRecords::buildingRole(TestRecords::member($ownerId), $buildingId, 'building.manager'),
        'granteeStaff' => TestRecords::buildingRole(TestRecords::member($granteeId), $buildingId, 'building.manager'),
        'granteeMember' => TestRecords::member($granteeId),
    ];
}

describe('building memberships of each organization (D68-1)', function () {
    it('show the owner only its own people in its building', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['ownerAdmin'], $world['owner']);

        // Act
        $visible = DB::table('building_memberships')->where('building_id', $world['building'])->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$world['ownerStaff']]);
    });

    it('show the grantee only its own people in the granted building', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['granteeAdmin'], $world['grantee']);

        // Act
        $visible = DB::table('building_memberships')->where('building_id', $world['building'])->pluck('id')->all();

        // Assert
        expect($visible)->toBe([$world['granteeStaff']]);
    });

    it('hide the grantee\'s people once the grant is revoked', function () {
        // Arrange
        $world = sharedBuilding();
        DB::table('building_access_grants')->where('building_id', $world['building'])->update(['status' => 'revoked']);
        actAs($world['granteeAdmin'], $world['grantee']);

        // Act
        $visible = DB::table('building_memberships')->where('id', $world['granteeStaff'])->exists();

        // Assert
        expect($visible)->toBeFalse();
    });

    it('let the grantee place its own member in the granted building', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['granteeAdmin'], $world['grantee']);

        // Act
        DB::table('building_memberships')->insert(['building_id' => $world['building'], 'organization_membership_id' => $world['granteeMember']]);

        // Assert
        expect(DB::table('building_memberships')->where('organization_membership_id', $world['granteeMember'])->exists())->toBeTrue();
    });

    it('refuse the owner placing a grantee member in its building', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['ownerAdmin'], $world['owner']);

        // Act & Assert
        expect(fn () => DB::table('building_memberships')->insert(['building_id' => $world['building'], 'organization_membership_id' => $world['granteeMember']]))
            ->toThrow(QueryException::class, 'new row violates row-level security policy for table "building_memberships"');
    });

    it('cannot be revoked by another organization', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['granteeAdmin'], $world['grantee']);

        // Act
        DB::table('building_memberships')->where('id', $world['ownerStaff'])->update(['status' => 'revoked']);

        // Assert
        actAs($world['ownerAdmin'], $world['owner']);
        expect(DB::table('building_memberships')->where('id', $world['ownerStaff'])->value('status'))->toBe('active');
    });

    it('keep their roles from another organization', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['ownerAdmin'], $world['owner']);

        // Act
        DB::table('building_membership_roles')->where('building_membership_id', $world['granteeStaff'])->delete();

        // Assert
        actAs($world['granteeAdmin'], $world['grantee']);
        expect(DB::table('building_membership_roles')->where('building_membership_id', $world['granteeStaff'])->count())->toBe(1);
    });

    it('show each organization only its own people\'s roles', function () {
        // Arrange
        $world = sharedBuilding();
        actAs($world['ownerAdmin'], $world['owner']);

        // Act
        $visible = DB::table('building_membership_roles')
            ->whereIn('building_membership_id', [$world['ownerStaff'], $world['granteeStaff']])
            ->pluck('building_membership_id')->all();

        // Assert
        expect($visible)->toBe([$world['ownerStaff']]);
    });
});
