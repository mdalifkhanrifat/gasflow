<?php

/**
 * Resetting a lost two-factor sign-in (D64-3, D65-5): the platform super
 * admin, with a recent password and a reason, resets a member of the
 * organization they are switched into (or a user they created); the reset is
 * written as that user and audited. A locked-out super admin is reset by an
 * artisan command under the logged maintenance override.
 */

use App\Console\Commands\Lifecycle\MaintenanceOverrideCommand;
use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

const RESET_REASON = 'Lost the phone and the printed recovery codes';

/**
 * A super admin with two-factor on, switched into a new organization with a
 * member who uses two-factor and is signed in on one device.
 *
 * @return array{super: User, member: User, organization: int, session: int}
 */
function resetWorld(): array
{
    $super = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $super->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
    $organizationId = TestRecords::organization();
    $member = User::factory()->withTwoFactor()->create();
    TestRecords::membership($organizationId, $member->id);

    return [
        'super' => $super,
        'member' => $member,
        'organization' => $organizationId,
        'session' => TestRecords::accessSession($member->id),
    ];
}

/**
 * The super admin's request, switched into the world's organization, with a
 * recent password, under row-level security.
 *
 * @param  array{super: User, organization: int}  $world
 */
function asSwitchedSuperAdmin(array $world, bool $recentPassword = true): void
{
    $publicId = (string) DB::table('organizations')->where('id', $world['organization'])->value('public_id');
    test()->actingAs($world['super'])->withSession([
        TenantChoice::SESSION_KEY => ['organization_id' => $world['organization'], 'building_id' => null, 'switched_into' => $publicId],
        ...($recentPassword ? ['auth.password_confirmed_at' => time()] : []),
    ]);
    useAppRole();
}

function resetTwoFactorOf(User $user, ?string $reason = RESET_REASON): TestResponse
{
    return test()->postJson("/api/v1/users/{$user->public_id}/two-factor-reset", $reason === null ? [] : ['reason' => $reason]);
}

describe('a reset by the super admin', function () {
    it('clears the member\'s two-factor sign-in', function () {
        // Arrange
        $world = resetWorld();
        asSwitchedSuperAdmin($world);

        // Act
        resetTwoFactorOf($world['member'])->assertNoContent();

        // Assert
        $row = DB::table('users')->where('id', $world['member']->id)->first();
        expect([$row->two_factor_secret, $row->two_factor_recovery_codes, $row->two_factor_confirmed_at, $row->mfa_enabled])
            ->toBe([null, null, null, false]);
    });

    it('revokes every open session of the member', function () {
        // Arrange
        $world = resetWorld();
        asSwitchedSuperAdmin($world);

        // Act
        resetTwoFactorOf($world['member']);

        // Assert
        DB::statement('RESET ROLE');
        $session = DB::table('access_sessions')->where('id', $world['session'])->first();
        expect([$session->status, $session->end_reason])->toBe(['revoked', 'revoked']);
    });

    it('renews the member\'s remember-me token', function () {
        // Arrange
        $world = resetWorld();
        $before = DB::table('users')->where('id', $world['member']->id)->value('remember_token');
        asSwitchedSuperAdmin($world);

        // Act
        resetTwoFactorOf($world['member']);

        // Assert
        expect(DB::table('users')->where('id', $world['member']->id)->value('remember_token'))->not->toBe($before);
    });

    it('is audited with its reason as the super admin\'s, in the organization', function () {
        // Arrange
        $world = resetWorld();
        asSwitchedSuperAdmin($world);

        // Act
        resetTwoFactorOf($world['member']);

        // Assert
        $entry = DB::table('audit_logs')->where('action', 'mfa.reset')->sole();
        expect([$entry->subject_id, $entry->actor_user_id, $entry->organization_id, $entry->reason])
            ->toBe([$world['member']->id, $world['super']->id, $world['organization'], RESET_REASON]);
    });

    it('reaches a user the super admin created, without a switch', function () {
        // Arrange
        $world = resetWorld();
        setDatabaseContext(['user_id' => $world['super']->id]);
        $created = User::factory()->withTwoFactor()->create();
        nextRequest();
        $this->actingAs($world['super'])->withSession(['auth.password_confirmed_at' => time()]);
        useAppRole();

        // Act
        resetTwoFactorOf($created)->assertNoContent();

        // Assert
        expect(DB::table('users')->where('id', $created->id)->value('two_factor_confirmed_at'))->toBeNull();
    });
});

describe('a reset', function () {
    it('needs a recent password', function () {
        // Arrange
        $world = resetWorld();
        asSwitchedSuperAdmin($world, recentPassword: false);

        // Act
        $response = resetTwoFactorOf($world['member']);

        // Assert
        $response->assertStatus(423)->assertJsonPath('reason', 'password_confirmation_required');
    });

    it('needs a reason', function () {
        // Arrange
        $world = resetWorld();
        asSwitchedSuperAdmin($world);

        // Act
        $response = resetTwoFactorOf($world['member'], 'lost it');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('is not the super admin\'s own, even as a member there', function () {
        // Arrange
        $world = resetWorld();
        TestRecords::membership($world['organization'], $world['super']->id);
        asSwitchedSuperAdmin($world);

        // Act
        $response = resetTwoFactorOf($world['super']);

        // Assert
        $response->assertNotFound();
    });

    it('does not reach a user outside the switched organization', function () {
        // Arrange
        $world = resetWorld();
        $stranger = User::factory()->withTwoFactor()->create();
        TestRecords::membership(TestRecords::organization(), $stranger->id);
        asSwitchedSuperAdmin($world);

        // Act
        $response = resetTwoFactorOf($stranger);

        // Assert
        $response->assertNotFound();
        expect(DB::table('users')->where('id', $stranger->id)->value('two_factor_confirmed_at'))->not->toBeNull();
    });

    it('is refused to an organization admin', function () {
        // Arrange
        $world = resetWorld();
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($world['organization'], $admin->id), 'organization.admin');
        $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()]);
        useAppRole();

        // Act
        $response = resetTwoFactorOf($world['member']);

        // Assert
        $response->assertForbidden();
    });

    it('needs the super admin\'s own two-factor', function () {
        // Arrange
        $world = resetWorld();
        DB::table('users')->where('id', $world['super']->id)->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null]);
        $world['super']->refresh();
        asSwitchedSuperAdmin($world);

        // Act
        $response = resetTwoFactorOf($world['member']);

        // Assert
        $response->assertForbidden()->assertJsonPath('reason', 'two_factor_required');
    });
});

describe('the console reset of a locked-out super admin', function () {
    beforeEach(function () {
        $this->operator = DB::connection(MaintenanceOverrideCommand::CONNECTION);
        $this->operator->beginTransaction();
        $this->adminId = fixturePlatformAdminId();
        $this->operator->select('select set_config(?, ?, true)', ['app.user_id', (string) $this->adminId]);
        $this->operator->table('users')->where('id', $this->adminId)
            ->update(['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => 'codes', 'two_factor_confirmed_at' => now()]);
        // Runs in tearDown even when the test fails, so the committed fixture row is never left locked.
        $this->beforeApplicationDestroyed(function (): void {
            while ($this->operator->transactionLevel() > 0) {
                $this->operator->rollBack();
            }
        });
    });

    it('clears their two-factor under the override after the typed confirmation', function () {
        // Arrange: the fixture super admin uses two-factor

        // Act
        $this->artisan('identity:reset-two-factor', ['email' => 'platform-admin@fixture.test', '--reason' => RESET_REASON])
            ->expectsQuestion('Type '.MaintenanceOverrideCommand::CONFIRMATION.' to commit these changes', MaintenanceOverrideCommand::CONFIRMATION)
            ->assertSuccessful()
            ->run();

        // Assert
        expect($this->operator->table('users')->where('id', $this->adminId)->value('two_factor_confirmed_at'))->toBeNull();
    });

    it('is audited with its reason', function () {
        // Arrange: the fixture super admin uses two-factor

        // Act
        $this->artisan('identity:reset-two-factor', ['email' => 'platform-admin@fixture.test', '--reason' => RESET_REASON])
            ->expectsQuestion('Type '.MaintenanceOverrideCommand::CONFIRMATION.' to commit these changes', MaintenanceOverrideCommand::CONFIRMATION)
            ->assertSuccessful()
            ->run();

        // Assert
        expect($this->operator->table('audit_logs')->where(['action' => 'mfa.reset', 'subject_id' => $this->adminId])->value('reason'))
            ->toBe(RESET_REASON);
    });

    it('revokes their open sessions', function () {
        // Arrange
        $sessionId = (int) $this->operator->table('access_sessions')->insertGetId(['user_id' => $this->adminId, 'client_type' => 'browser']);

        // Act
        $this->artisan('identity:reset-two-factor', ['email' => 'platform-admin@fixture.test', '--reason' => RESET_REASON])
            ->expectsQuestion('Type '.MaintenanceOverrideCommand::CONFIRMATION.' to commit these changes', MaintenanceOverrideCommand::CONFIRMATION)
            ->assertSuccessful()
            ->run();

        // Assert
        expect($this->operator->table('access_sessions')->where('id', $sessionId)->value('status'))->toBe('revoked');
    });

    it('refuses an unknown email', function () {
        // Arrange: nobody has this email

        // Act & Assert
        $this->artisan('identity:reset-two-factor', ['email' => 'nobody@example.test', '--reason' => RESET_REASON])
            ->assertFailed()
            ->run();
    });
});
