<?php

/**
 * Access to a building ends by itself after its last day (Phase 10F,
 * V7.83), and the placements of the grantee's people with it (V7.35).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->buildingId = TestRecords::building();
    $this->ownerId = (int) DB::table('buildings')->where('id', $this->buildingId)->value('tenant_organization_id');
    $this->granteeId = TestRecords::organization();
    // A grant since last month until the given day from today (null: open).
    $this->grant = fn (?int $lastDay, array $with = []): int => TestRecords::accessGrant($this->buildingId, $this->granteeId, [
        'valid_from' => today()->subMonth()->toDateString(), 'valid_to' => $lastDay === null ? null : today()->addDays($lastDay)->toDateString(), ...$with,
    ]);
    // As the scheduler runs it: the runtime role, nobody signed in.
    $this->sweep = function (): string {
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();
        Artisan::call('tenancy:expire-access-grants');
        DB::statement('RESET ROLE');

        return Artisan::output();
    };
    $this->status = fn (int $id) => DB::table('building_access_grants')->where('id', $id)->value('status');
});

describe('the sweep', function () {
    it('expires a grant after its last day', function () {
        // Arrange
        $id = ($this->grant)(-1);

        // Act
        $output = ($this->sweep)();

        // Assert
        expect(($this->status)($id))->toBe('expired')->and($output)->toContain('1 building access grant(s) expired.');
    });

    it('leaves a grant that still runs', function (?int $lastDay) {
        // Arrange
        $id = ($this->grant)($lastDay);

        // Act
        ($this->sweep)();

        // Assert
        expect(($this->status)($id))->toBe('active');
    })->with(['on its last day' => [0], 'later' => [5], 'without an end' => [null]]);

    it('leaves a revoked grant revoked', function () {
        // Arrange
        $id = ($this->grant)(-1, ['status' => 'revoked']);

        // Act
        ($this->sweep)();

        // Assert
        expect(($this->status)($id))->toBe('revoked');
    });

    it('ends the placements of the grantee in that building', function () {
        // Arrange
        $grantId = ($this->grant)(5);
        $placementId = DB::table('building_memberships')->insertGetId([
            'building_id' => $this->buildingId, 'organization_membership_id' => TestRecords::member($this->granteeId), 'valid_from' => now()->subDays(10),
        ]);
        DB::table('building_access_grants')->where('id', $grantId)->update(['valid_to' => today()->subDay()->toDateString()]);

        // Act
        ($this->sweep)();

        // Assert
        expect(DB::table('building_memberships')->where('id', $placementId)->value('status'))->toBe('revoked');
    });

    it('keeps them while another grant runs', function () {
        // Arrange
        $grantId = ($this->grant)(5);
        ($this->grant)(null, ['access_role' => 'meter_reader']);
        $placementId = DB::table('building_memberships')->insertGetId([
            'building_id' => $this->buildingId, 'organization_membership_id' => TestRecords::member($this->granteeId), 'valid_from' => now()->subDays(10),
        ]);
        DB::table('building_access_grants')->where('id', $grantId)->update(['valid_to' => today()->subDay()->toDateString()]);

        // Act
        ($this->sweep)();

        // Assert
        expect([($this->status)($grantId), DB::table('building_memberships')->where('id', $placementId)->value('status')])->toBe(['expired', 'active']);
    });
});

describe('the permission to end access', function () {
    it('is still needed before the last day has passed', function (string $status) {
        // Arrange
        $id = ($this->grant)(0);
        setDatabaseContext(['user_id' => '', 'organization_id' => $this->ownerId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $id)->update(['status' => $status]))
            ->toThrow(QueryException::class, 'needs permission building_access.revoke');
    })->with(['expired', 'revoked']);

    it('is still needed to move the last day while ending it', function () {
        // Arrange
        $id = ($this->grant)(-1);
        setDatabaseContext(['user_id' => '', 'organization_id' => $this->ownerId]);
        useAppRole();

        // Act & Assert
        expect(fn () => DB::table('building_access_grants')->where('id', $id)->update(['status' => 'expired', 'valid_to' => today()->subDays(3)->toDateString()]))
            ->toThrow(QueryException::class, 'needs permission building_access.revoke');
    });
});
