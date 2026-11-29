<?php

/**
 * Two-factor required for the platform super admin and the organization
 * admin (D63 Q2, D58 Q5): such a user without confirmed two-factor may sign
 * in, but only reaches the routes that let them set it up, and cannot turn
 * it off once on.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Fortify;
use Tests\Support\TestRecords;

/**
 * A user who is a member of a new organization with the given role, with
 * two-factor confirmed or not, signed in under the runtime role.
 */
function memberSignedIn(string $role, bool $twoFactor = false): User
{
    $user = User::factory()->create($twoFactor ? [
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('["a-code","b-code","c-code"]'),
        'two_factor_confirmed_at' => now(),
    ] : []);
    TestRecords::membershipRole(TestRecords::membership(TestRecords::organization(), $user->id), $role);
    useAppRole();
    test()->actingAs($user);

    return $user;
}

describe('a user who must set up two-factor', function () {
    it('is stopped in Bangla with the reason', function () {
        // Arrange
        memberSignedIn('organization.admin');

        // Act
        $response = $this->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertForbidden()->assertExactJson([
            'message' => 'চালিয়ে যেতে দুই ধাপে সাইন-ইন চালু করুন।',
            'reason' => 'two_factor_required',
        ]);
    });

    it('is stopped as a platform super admin', function () {
        // Arrange
        $user = User::factory()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        useAppRole();
        $this->actingAs($user);

        // Act
        $response = $this->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertForbidden()->assertJson(['reason' => 'two_factor_required']);
    });

    it('is still stopped while the new secret waits for its first code', function () {
        // Arrange
        $user = memberSignedIn('organization.admin', twoFactor: true);
        DB::statement('reset role');
        DB::table('users')->where('id', $user->id)->update(['two_factor_confirmed_at' => null]);
        $user->two_factor_confirmed_at = null; // the signed-in model, as the next request would load it
        useAppRole();

        // Act
        $response = $this->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertForbidden();
    });

    it('may still use the routes that set it up', function (string $method, string $uri) {
        // Arrange
        memberSignedIn('organization.admin');
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Act
        $response = $this->json($method, $uri);

        // Assert
        expect((string) $response->getContent())->not->toContain('two_factor_required');
    })->with([
        'current user' => ['GET', '/api/v1/me'],
        'language' => ['GET', '/api/v1/locale'],
        'language choice' => ['PUT', '/api/v1/locale'],
        'status catalogue' => ['GET', '/api/v1/statuses'],
        'device' => ['PUT', '/api/v1/devices/0b9a1d6e-6f0e-4c1e-9a55-3c1f0d2a7b10'],
        'verification email' => ['POST', '/api/v1/auth/email/verification-notification'],
        'verification link' => ['GET', '/api/v1/auth/email/verify/1/hash'],
        'password confirmation' => ['POST', '/api/v1/auth/user/confirm-password'],
        'password confirmation status' => ['GET', '/api/v1/auth/user/confirmed-password-status'],
        'new secret' => ['POST', '/api/v1/auth/user/two-factor-authentication'],
        'first code' => ['POST', '/api/v1/auth/user/confirmed-two-factor-authentication'],
        'QR code' => ['GET', '/api/v1/auth/user/two-factor-qr-code'],
        'secret key' => ['GET', '/api/v1/auth/user/two-factor-secret-key'],
        'recovery codes' => ['GET', '/api/v1/auth/user/two-factor-recovery-codes'],
        'sign-out' => ['POST', '/api/v1/auth/logout'],
    ]);

    it('may not regenerate recovery codes or switch it off before setting it up', function (string $method, string $uri) {
        // Arrange
        memberSignedIn('organization.admin');
        $this->withSession(['auth.password_confirmed_at' => time()]);

        // Act
        $response = $this->json($method, $uri);

        // Assert
        $response->assertForbidden();
    })->with([
        'regenerate' => ['POST', '/api/v1/auth/user/two-factor-recovery-codes'],
        'switch off' => ['DELETE', '/api/v1/auth/user/two-factor-authentication'],
    ]);

    it('works once two-factor is confirmed', function () {
        // Arrange
        memberSignedIn('organization.admin', twoFactor: true);

        // Act
        $response = $this->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertOk();
    });

    it('cannot switch it off once on', function () {
        // Arrange
        $user = memberSignedIn('organization.admin', twoFactor: true);
        $this->withSession(['auth.password_confirmed_at' => time()]);

        // Act
        $response = $this->deleteJson('/api/v1/auth/user/two-factor-authentication');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors([
            'two_factor' => 'আপনার ভূমিকার জন্য দুই ধাপে সাইন-ইন বাধ্যতামূলক, তাই এটি বন্ধ করা যাবে না।',
        ]);
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeTrue();
    });
});

describe('a user who may choose', function () {
    it('works without two-factor', function () {
        // Arrange
        memberSignedIn('organization.vendor_staff');

        // Act
        $response = $this->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertOk();
    });

    it('may switch it off', function () {
        // Arrange
        $user = memberSignedIn('organization.vendor_staff', twoFactor: true);
        $this->withSession(['auth.password_confirmed_at' => time()]);

        // Act
        $response = $this->deleteJson('/api/v1/auth/user/two-factor-authentication');

        // Assert
        $response->assertOk();
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeFalse();
    });
});

describe('the current user (D63)', function () {
    it('says two-factor is required for an admin', function () {
        // Arrange
        memberSignedIn('organization.admin');

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        expect($response->json('data.user.mfa_required'))->toBeTrue();
    });

    it('says how many recovery codes are left', function () {
        // Arrange
        memberSignedIn('organization.vendor_staff', twoFactor: true);

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        expect($response->json('data.user'))->toMatchArray(['mfa_enabled' => true, 'mfa_required' => false, 'recovery_codes_left' => 3]);
    });
});
