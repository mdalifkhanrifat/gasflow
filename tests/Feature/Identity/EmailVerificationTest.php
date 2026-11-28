<?php

/**
 * Email verification through Fortify (D58): a signed-in user asks for the
 * email and follows its signed link; the user's own row records it (D59).
 */

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\Support\TestLicense;

/**
 * A signed-in user whose email is not verified yet, on the runtime role.
 */
function unverifiedUser(): User
{
    $user = User::factory()->unverified()->create();
    useAppRole();
    test()->actingAs($user);

    return $user;
}

/**
 * The signed link the verification email carries.
 */
function verificationLink(User $user): string
{
    return URL::temporarySignedRoute('verification.verify', now()->addHour(), [
        'id' => $user->id,
        'hash' => sha1($user->email),
    ]);
}

function verifiedAt(User $user): mixed
{
    DB::statement('reset role');

    return DB::table('users')->where('id', $user->id)->value('email_verified_at');
}

describe('asking for the verification email', function () {
    it('sends it to a user whose email is not verified', function () {
        // Arrange
        Notification::fake();
        $user = unverifiedUser();

        // Act
        $response = $this->postJson('/api/v1/auth/email/verification-notification');

        // Assert
        $response->assertAccepted();
        Notification::assertSentTo($user, VerifyEmail::class);
    });

    it('sends nothing once the email is verified', function () {
        // Arrange
        Notification::fake();
        $user = User::factory()->create();
        useAppRole();
        $this->actingAs($user);

        // Act
        $response = $this->postJson('/api/v1/auth/email/verification-notification');

        // Assert
        $response->assertNoContent();
        Notification::assertNothingSent();
    });

    it('still works while the license is locked', function () {
        // Arrange
        Notification::fake();
        $user = unverifiedUser();
        TestLicense::remove($this->app);

        // Act
        $this->postJson('/api/v1/auth/email/verification-notification');

        // Assert
        Notification::assertSentTo($user, VerifyEmail::class);
    });
});

describe('following the link', function () {
    it('verifies the email and opens the app', function () {
        // Arrange
        $user = unverifiedUser();

        // Act
        $response = $this->get(verificationLink($user));

        // Assert
        $response->assertRedirect('/?verified=1');
        expect(verifiedAt($user))->not->toBeNull();
    });

    it('refuses a link with a changed signature', function () {
        // Arrange
        $user = unverifiedUser();

        // Act
        $response = $this->get(verificationLink($user).'0');

        // Assert
        $response->assertForbidden();
        expect(verifiedAt($user))->toBeNull();
    });

    it('refuses the link of another user', function () {
        // Arrange
        $other = User::factory()->unverified()->create();
        $user = unverifiedUser();

        // Act
        $response = $this->get(verificationLink($other));

        // Assert
        $response->assertForbidden();
        expect(verifiedAt($other))->toBeNull();
    });

    it('sends a guest to the sign-in page', function () {
        // Arrange
        $user = User::factory()->unverified()->create();
        useAppRole();

        // Act
        $response = $this->get(verificationLink($user));

        // Assert
        $response->assertRedirect('/login');
    });
});
