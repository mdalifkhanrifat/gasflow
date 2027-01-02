<?php

/**
 * Who reads and writes the trail of an organization, and the licences
 * (Phase 11A, design V7.85).
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * An organization whose manager changed a customer and whose audit log has an
 * entry by somebody else; then the runtime role, as a member with the role.
 *
 * @return array{int, int} the organization and the member
 */
function readTrailAs(string $role): array
{
    $organizationId = TestRecords::organization();
    $writer = TestRecords::user();
    setDatabaseContext(['organization_id' => $organizationId, 'user_id' => $writer]);
    $customer = TestRecords::customer($organizationId);
    DB::table('customers')->where('id', $customer)->update(['status' => 'inactive']);
    DB::table('audit_logs')->insert(['organization_id' => $organizationId, 'action' => 'x', 'subject_type' => 'x', 'subject_id' => 1]);

    $reader = TestRecords::user();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $reader), $role);
    useAppRole();
    setDatabaseContext(['organization_id' => $organizationId, 'user_id' => $reader]);

    return [$organizationId, $reader];
}

describe('the trail of an organization', function () {
    it('is read by its administrator', function (string $trail) {
        // Arrange
        [$organizationId] = readTrailAs('organization.admin');

        // Act
        $seen = DB::table($trail)->where('organization_id', $organizationId)->count();

        // Assert
        expect($seen)->toBeGreaterThan(0);
    })->with(['audit_logs', 'data_change_logs', 'status_change_logs']);

    it('is hidden from a member without audit.view', function (string $trail) {
        // Arrange
        [, $reader] = readTrailAs('organization.vendor_staff');

        // Act
        $seen = DB::table($trail)->where('actor_user_id', '<>', $reader)->count();

        // Assert
        expect($seen)->toBe(0);
    })->with(['audit_logs', 'data_change_logs', 'status_change_logs']);

    it('shows a member what they did themselves', function () {
        // Arrange
        [$organizationId, $reader] = readTrailAs('organization.vendor_staff');
        DB::statement('RESET ROLE');
        TestRecords::customer($organizationId);
        useAppRole();

        // Act
        $actors = DB::table('data_change_logs')->where('entity_name', 'customers')->distinct()->pluck('actor_user_id');

        // Assert
        expect($actors->all())->toBe([$reader]);
    });

    it('takes an audit entry from its administrator', function () {
        // Arrange
        [$organizationId, $reader] = readTrailAs('organization.admin');

        // Act
        DB::table('audit_logs')->insert(['organization_id' => $organizationId, 'action' => 'y', 'subject_type' => 'x', 'subject_id' => 1]);

        // Assert
        expect(DB::table('audit_logs')->where('action', 'y')->value('actor_user_id'))->toBe($reader);
    });

    it('takes no audit entry from a member without audit.view', function () {
        // Arrange
        [$organizationId] = readTrailAs('organization.vendor_staff');

        // Act & Assert
        expect(fn () => DB::table('audit_logs')->insert(['organization_id' => $organizationId, 'action' => 'forged', 'subject_type' => 'x', 'subject_id' => 1]))
            ->toThrow(QueryException::class, 'row-level security policy for table "audit_logs"');
    });
});

describe('the licences', function () {
    it('are hidden from an organization', function () {
        // Arrange
        TestRecords::issuedLicense();
        readTrailAs('organization.admin');

        // Act
        $seen = DB::table('licenses')->count() + DB::table('license_signing_keys')->count();

        // Assert
        expect($seen)->toBe(0);
    });

    it('are read by the platform', function () {
        // Arrange
        $license = TestRecords::issuedLicense();
        useAppRole();
        setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);

        // Act
        $seen = DB::table('licenses')->where('id', $license)->exists();

        // Assert
        expect($seen)->toBeTrue();
    });

    it('take a signing key from nobody, the platform included', function (Closure $as) {
        // Arrange
        $as();

        // Act & Assert
        expect(fn () => DB::table('license_signing_keys')->insert(['key_id' => 'forged', 'public_key' => 'AAAA']))
            ->toThrow(QueryException::class, 'row-level security policy for table "license_signing_keys"');
    })->with([
        'an administrator' => [fn () => readTrailAs('organization.admin')],
        'the platform' => [function (): void {
            useAppRole();
            setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);
        }],
    ]);
});
