<?php

/**
 * Platform staff switch into one organization (D58 Q4, D61-2, D62): only with
 * an active platform role holding platform.organization_switch, validated on
 * the server, kept in the server session, written to the organization's audit
 * trail on entering and leaving, still one organization at a time (never a
 * cross-tenant read), and there they only read and give roles.
 */

use App\Actions\Tenancy\LeaveOrganizationSwitch;
use App\Actions\Tenancy\SwitchIntoOrganization;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

const SWITCH_BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) Chrome/131.0.0.0 Safari/537.36';

beforeEach(function () {
    Route::middleware('web')->get('/_test/switch-context', fn () => [
        'organization_id' => (string) DB::scalar("select current_setting('app.organization_id', true)"),
        'buildings' => DB::table('buildings')->orderBy('id')->pluck('id')->all(),
    ]);
});

/**
 * A platform super admin (no membership anywhere), with the two-factor the role requires.
 */
function platformStaff(): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $user;
}

/**
 * A new organization with its public id.
 *
 * @return array{int, string}
 */
function switchTarget(): array
{
    $organizationId = TestRecords::organization();

    return [$organizationId, (string) DB::table('organizations')->where('id', $organizationId)->value('public_id')];
}

function switchInto(User $user, string $publicId): TestResponse
{
    return test()->actingAs($user)
        ->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeaders(['User-Agent' => SWITCH_BROWSER])
        ->putJson('/api/v1/tenancy/platform-switch', ['organization' => $publicId]);
}

function nextSwitchRequest(): void
{
    app()->forgetScopedInstances();
    setDatabaseContext(['user_id' => '', 'organization_id' => '', 'session_id' => '']);
}

/**
 * The audit entries of an organization, read past row-level security.
 *
 * @return list<object>
 */
function auditEntriesOf(int $organizationId): array
{
    DB::statement('reset role');

    return DB::table('audit_logs')->where('organization_id', $organizationId)->orderBy('id')->get()->all();
}

describe('switching into an organization', function () {
    it('works in it from the next request', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        useAppRole();

        // Act
        switchInto($staff, $publicId)->assertNoContent();

        // Assert
        nextSwitchRequest();
        expect($this->actingAs($staff)->getJson('/_test/switch-context')->json('organization_id'))->toBe((string) $organizationId);
    });

    it('shows the switch in the context', function () {
        // Arrange
        $staff = platformStaff();
        [, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        $response = $this->actingAs($staff)->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertJsonPath('data.organization.id', $publicId)->assertJsonPath('data.platform_switch', true);
    });

    it('is written to the organization\'s audit trail', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        useAppRole();

        // Act
        switchInto($staff, $publicId);

        // Assert
        $entry = auditEntriesOf($organizationId)[0];
        expect([$entry->action, $entry->subject_type, $entry->subject_id, $entry->actor_user_id, $entry->ip_address, $entry->user_agent])
            ->toBe([SwitchIntoOrganization::AUDIT_ACTION, 'organization', $organizationId, $staff->id, '203.0.113.9', SWITCH_BROWSER]);
    });

    it('is written once when repeated', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        switchInto($staff, $publicId)->assertNoContent();

        // Assert
        expect(auditEntriesOf($organizationId))->toHaveCount(1);
    });

    it('moves the access session into the organization', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        $sessionId = TestRecords::accessSession($staff->id);
        $this->withSession([TrackedAccessSession::SESSION_KEY => ['id' => $sessionId, 'user_id' => $staff->id, 'seen_at' => now()->getTimestamp()]]);
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        $this->actingAs($staff)->getJson('/_test/switch-context');

        // Assert
        DB::statement('reset role');
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('organization_id'))->toBe($organizationId);
    });

    it('shows only that organization\'s rows', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        $ownBuildingId = TestRecords::building($organizationId);
        TestRecords::building();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        $buildings = $this->actingAs($staff)->getJson('/_test/switch-context')->json('buildings');

        // Assert
        expect($buildings)->toBe([$ownBuildingId]);
    });

    it('leaves the earlier organization first (audited)', function () {
        // Arrange
        $staff = platformStaff();
        [$firstId, $firstPublicId] = switchTarget();
        [, $secondPublicId] = switchTarget();
        useAppRole();
        switchInto($staff, $firstPublicId);
        nextSwitchRequest();

        // Act
        switchInto($staff, $secondPublicId);

        // Assert
        expect(array_column(auditEntriesOf($firstId), 'action'))
            ->toBe([SwitchIntoOrganization::AUDIT_ACTION, LeaveOrganizationSwitch::AUDIT_ACTION]);
    });

    it('refuses a user without a platform role', function () {
        // Arrange
        [$organizationId, $publicId] = switchTarget();
        $user = User::factory()->create();
        TestRecords::membership($organizationId, $user->id);
        useAppRole();

        // Act
        $response = switchInto($user, $publicId);

        // Assert
        $response->assertJsonValidationErrors(['organization' => 'এই প্রতিষ্ঠানে আপনি কাজ করতে পারবেন না।']);
    });

    it('refuses a platform role without the switch permission', function () {
        // Arrange
        [, $publicId] = switchTarget();
        $user = User::factory()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::role('platform')]);
        useAppRole();

        // Act
        $response = switchInto($user, $publicId);

        // Assert
        $response->assertJsonValidationErrors(['organization' => 'এই প্রতিষ্ঠানে আপনি কাজ করতে পারবেন না।']);
    });

    it('moves on into another organization while switched in', function () {
        // Arrange
        $staff = platformStaff();
        [, $firstPublicId] = switchTarget();
        [$secondId, $secondPublicId] = switchTarget();
        useAppRole();
        switchInto($staff, $firstPublicId);
        nextSwitchRequest();
        $this->actingAs($staff)->getJson('/_test/switch-context');
        nextSwitchRequest();

        // Act
        switchInto($staff, $secondPublicId)->assertNoContent();

        // Assert
        expect(session(TenantChoice::SESSION_KEY.'.organization_id'))->toBe($secondId);
    });

    it('writes nothing when refused', function () {
        // Arrange
        [$organizationId, $publicId] = switchTarget();
        $user = User::factory()->create();
        useAppRole();

        // Act
        switchInto($user, $publicId);

        // Assert
        expect(auditEntriesOf($organizationId))->toBe([]);
    });

    it('refuses an unknown organization', function () {
        // Arrange
        $staff = platformStaff();
        useAppRole();

        // Act
        $response = switchInto($staff, str_repeat('0', 26));

        // Assert
        $response->assertJsonValidationErrors(['organization' => 'এই প্রতিষ্ঠানে আপনি কাজ করতে পারবেন না।']);
    });

    it('is only for a signed-in user', function () {
        // Arrange
        useAppRole();

        // Act
        $response = $this->putJson('/api/v1/tenancy/platform-switch', ['organization' => str_repeat('0', 26)]);

        // Assert
        $response->assertUnauthorized();
    });
});

describe('a switch in place', function () {
    it('ends once the platform role is switched off', function () {
        // Arrange
        $staff = platformStaff();
        [, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        DB::statement('reset role');
        DB::table('platform_user_roles')->where('user_id', $staff->id)->update(['is_active' => false]);
        useAppRole();
        nextSwitchRequest();

        // Act
        $organization = $this->actingAs($staff)->getJson('/_test/switch-context')->json('organization_id');

        // Assert
        expect([$organization, session(TenantChoice::SESSION_KEY.'.switched_into')])->toBe(['', null]);
    });

    it('is forgotten, also for a member of the organization, so a returning role does not resume it', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        TestRecords::membership($organizationId, $staff->id);
        useAppRole();
        switchInto($staff, $publicId);
        DB::statement('reset role');
        DB::table('platform_user_roles')->where('user_id', $staff->id)->update(['is_active' => false]);
        useAppRole();
        nextSwitchRequest();

        // Act
        $this->actingAs($staff)->getJson('/_test/switch-context');

        // Assert
        expect(session(TenantChoice::SESSION_KEY))
            ->toBe(['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => null]);
    });

    it('ends once the organization is deleted', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        DB::statement('reset role');
        DB::table('organizations')->where('id', $organizationId)->delete();
        useAppRole();
        nextSwitchRequest();

        // Act
        $organization = $this->actingAs($staff)->getJson('/_test/switch-context')->json('organization_id');

        // Assert
        expect($organization)->toBe('');
    });

    it('cannot be forged in the session by a user without a platform role', function () {
        // Arrange
        [$organizationId, $publicId] = switchTarget();
        $user = User::factory()->create();
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => $publicId]]);
        useAppRole();

        // Act
        $organization = $this->actingAs($user)->getJson('/_test/switch-context')->json('organization_id');

        // Assert
        expect($organization)->toBe('');
    });

    it('falls back to the user\'s own organization when it ends', function () {
        // Arrange
        $ownId = TestRecords::organization();
        [$organizationId, $publicId] = switchTarget();
        $user = User::factory()->create();
        TestRecords::membership($ownId, $user->id);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null, 'switched_into' => $publicId]]);
        useAppRole();

        // Act
        $organization = $this->actingAs($user)->getJson('/_test/switch-context')->json('organization_id');

        // Assert
        expect($organization)->toBe((string) $ownId);
    });
});

describe('leaving a switch', function () {
    it('is written to the organization\'s audit trail', function () {
        // Arrange
        $staff = platformStaff();
        [$organizationId, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        $this->actingAs($staff)->deleteJson('/api/v1/tenancy/platform-switch')->assertNoContent();

        // Assert
        $entry = auditEntriesOf($organizationId)[1];
        expect([$entry->action, $entry->actor_user_id])->toBe([LeaveOrganizationSwitch::AUDIT_ACTION, $staff->id]);
    });

    it('works in no organization from the next request', function () {
        // Arrange
        $staff = platformStaff();
        [, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();
        $this->actingAs($staff)->deleteJson('/api/v1/tenancy/platform-switch');
        nextSwitchRequest();

        // Act
        $organization = $this->actingAs($staff)->getJson('/_test/switch-context')->json('organization_id');

        // Assert
        expect($organization)->toBe('');
    });

    it('does nothing without a switch', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = User::factory()->create();
        TestRecords::membership($organizationId, $user->id);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $this->actingAs($user)->deleteJson('/api/v1/tenancy/platform-switch')->assertNoContent();

        // Assert
        expect([auditEntriesOf($organizationId), session(TenantChoice::SESSION_KEY.'.organization_id')])->toBe([[], $organizationId]);
    });

    it('happens when staff choose an organization they are a member of', function () {
        // Arrange
        $staff = platformStaff();
        $ownId = TestRecords::organization();
        TestRecords::membership($ownId, $staff->id);
        $ownPublicId = (string) DB::table('organizations')->where('id', $ownId)->value('public_id');
        [$organizationId, $publicId] = switchTarget();
        useAppRole();
        switchInto($staff, $publicId);
        nextSwitchRequest();

        // Act
        $this->actingAs($staff)->putJson('/api/v1/tenancy/organization', ['organization' => $ownPublicId])->assertNoContent();

        // Assert
        expect([array_column(auditEntriesOf($organizationId), 'action'), session(TenantChoice::SESSION_KEY)])->toBe([
            [SwitchIntoOrganization::AUDIT_ACTION, LeaveOrganizationSwitch::AUDIT_ACTION],
            ['organization_id' => $ownId, 'building_id' => null, 'switched_into' => null],
        ]);
    });
});
