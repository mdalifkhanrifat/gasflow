<?php

/**
 * Forgotten passwords through Fortify's JSON routes (D58), under row-level
 * security (D59): nobody is signed in, so the new password must still reach
 * the user's row.
 */

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

const NEW_PASSWORD = 'a much longer new passphrase';

/**
 * A user who forgot the password, then the runtime role for the requests.
 *
 * @param  array<string, mixed>  $attributes
 */
function forgetfulUser(array $attributes = []): User
{
    $user = User::factory()->create(['email' => 'rahim@example.com', ...$attributes]);
    useAppRole();

    return $user;
}

/**
 * A valid reset token of the user, as the emailed link carries it.
 */
function resetToken(User $user): string
{
    return Password::broker()->createToken($user);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function resetPassword(string $token, array $overrides = []): TestResponse
{
    return test()->postJson('/api/v1/auth/reset-password', [
        'token' => $token,
        'email' => 'rahim@example.com',
        'password' => NEW_PASSWORD,
        'password_confirmation' => NEW_PASSWORD,
        ...$overrides,
    ]);
}

/**
 * A column of the user's row, read past row-level security.
 */
function storedUserValue(User $user, string $column): mixed
{
    DB::statement('reset role');

    return DB::table('users')->where('id', $user->id)->value($column);
}

describe('asking for a reset link', function () {
    it('emails the link to the account', function () {
        // Arrange
        Notification::fake();
        $user = forgetfulUser();

        // Act
        $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'Rahim@Example.com']);

        // Assert
        $response->assertOk()->assertExactJson(['message' => __('passwords.sent')]);
        Notification::assertSentTo($user, ResetPassword::class);
    });

    it('answers the same for an email without an account and sends nothing', function () {
        // Arrange
        Notification::fake();
        forgetfulUser();

        // Act
        $response = $this->postJson('/api/v1/auth/forgot-password', ['email' => 'karim@example.com']);

        // Assert
        $response->assertOk()->assertExactJson(['message' => __('passwords.sent')]);
        Notification::assertNothingSent();
    });

    it('links to the Vue page on the configured address, whatever host was asked', function () {
        // Arrange
        Notification::fake();
        $user = forgetfulUser();

        // Act
        $this->postJson('http://attacker.example/api/v1/auth/forgot-password', ['email' => 'rahim@example.com']);

        // Assert
        Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $notification) => str_starts_with(
            $notification->toMail($user)->actionUrl,
            config('app.url')."/reset-password/{$notification->token}?email=rahim%40example.com",
        ));
    });

    it('still works while the license is locked', function () {
        // Arrange
        Notification::fake();
        $user = forgetfulUser();
        TestLicense::remove($this->app);

        // Act
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'rahim@example.com']);

        // Assert
        Notification::assertSentTo($user, ResetPassword::class);
    });
});

describe('setting a new password', function () {
    it('stores the new password in the account', function () {
        // Arrange
        $user = forgetfulUser();
        $token = resetToken($user);

        // Act
        $response = resetPassword($token);

        // Assert
        $response->assertOk();
        expect(Hash::check(NEW_PASSWORD, (string) storedUserValue($user, 'password')))->toBeTrue();
    });

    it('stops every remember-me cookie', function () {
        // Arrange
        $user = forgetfulUser(['remember_token' => 'old-remember-token']);
        $token = resetToken($user);

        // Act
        resetPassword($token);

        // Assert
        expect(storedUserValue($user, 'remember_token'))->not->toBe('old-remember-token');
    });

    it('signs every open session of the user out', function () {
        // Arrange
        $user = User::factory()->create(['email' => 'rahim@example.com']);
        $session = TestRecords::accessSession($user->id);
        useAppRole();
        $token = resetToken($user);

        // Act
        resetPassword($token)->assertOk();

        // Assert
        DB::statement('reset role');
        expect(DB::table('access_sessions')->where('id', $session)->value('status'))->toBe('revoked');
    });

    it('leaves the sessions of other users open', function () {
        // Arrange
        $user = User::factory()->create(['email' => 'rahim@example.com']);
        $other = TestRecords::accessSession(User::factory()->create()->id);
        $token = resetToken($user);

        // Act
        resetPassword($token)->assertOk();

        // Assert
        expect(DB::table('access_sessions')->where('id', $other)->value('status'))->toBe('active');
    });

    it('refuses a wrong token and keeps the password', function () {
        // Arrange
        $user = forgetfulUser();
        resetToken($user);

        // Act
        $response = resetPassword('not-the-token');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('email');
        expect(Hash::check(NEW_PASSWORD, (string) storedUserValue($user, 'password')))->toBeFalse();
    });

    it('refuses a password that is not confirmed', function () {
        // Arrange
        $user = forgetfulUser();
        $token = resetToken($user);

        // Act
        $response = resetPassword($token, ['password_confirmation' => 'something else entirely']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('password');
    });

    it('still works while the license is locked', function () {
        // Arrange
        $user = forgetfulUser();
        $token = resetToken($user);
        TestLicense::remove($this->app);

        // Act
        $response = resetPassword($token);

        // Assert
        $response->assertOk();
    });
});
