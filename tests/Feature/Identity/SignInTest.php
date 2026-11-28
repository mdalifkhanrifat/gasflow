<?php

/**
 * Sign-in and sign-out of the Vue app through Fortify's JSON routes (D58),
 * under row-level security (D59): every request runs as the runtime role.
 */

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestLicense;

const SIGN_IN = '/api/v1/auth/login';
const SIGN_OUT = '/api/v1/auth/logout';
const PASSWORD = 'correct horse battery staple';

/**
 * A user with the test password (in a factory state such as "suspended"),
 * then the runtime role for the request.
 *
 * @param  array<string, mixed>  $attributes
 */
function signInUser(?string $state = null, array $attributes = []): User
{
    $factory = User::factory()->state(['email' => 'rahim@example.com', 'password' => PASSWORD, ...$attributes]);
    $user = ($state ? $factory->{$state}() : $factory)->create();
    useAppRole();

    return $user;
}

describe('signing in', function () {
    it('signs in an active user with the right password', function () {
        // Arrange
        $user = signInUser();

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'Rahim@Example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertOk()->assertExactJson(['two_factor' => false]);
        expect(Auth::id())->toBe($user->id);
    });

    it('refuses a wrong password with the general message', function () {
        // Arrange
        signInUser();

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => 'wrong password']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['email' => trans('auth.failed')]);
        expect(Auth::check())->toBeFalse();
    });

    it('refuses an unknown email with the same message', function () {
        // Arrange
        signInUser();

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'karim@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['email' => trans('auth.failed')]);
    });

    it('refuses an account that is not active with the same message', function (string $state) {
        // Arrange
        signInUser($state);

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['email' => trans('auth.failed')]);
        expect(Auth::check())->toBeFalse();
    })->with(['invited', 'suspended', 'closed']);

    it('refuses an active account that an administrator switched off', function () {
        // Arrange
        User::factory()->create(['email' => 'rahim@example.com', 'password' => PASSWORD])->deactivate('Left the company');
        useAppRole();

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['email' => trans('auth.failed')]);
    });

    it('remembers the device when asked', function () {
        // Arrange
        $user = signInUser(attributes: ['remember_token' => null]);

        // Act
        $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => PASSWORD, 'remember' => true]);

        // Assert
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('remember_token'))->toBeString();
    });

    it('stops an email after five failed attempts, in any spelling', function () {
        // Arrange
        signInUser();
        foreach (range(1, 5) as $attempt) { // Fortify's limit: five failures per email and address
            $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => "wrong {$attempt}"]);
        }

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'RAHIM@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertTooManyRequests();
        expect(Auth::check())->toBeFalse();
    });

    it('still works while the license is locked', function () {
        // Arrange
        signInUser();
        TestLicense::remove($this->app);

        // Act
        $response = $this->postJson(SIGN_IN, ['email' => 'rahim@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertOk();
    });
});

describe('signing out', function () {
    it('signs the user out', function () {
        // Arrange
        $user = signInUser();
        $this->actingAs($user);

        // Act
        $response = $this->postJson(SIGN_OUT);

        // Assert
        $response->assertNoContent();
        expect(Auth::guard('web')->check())->toBeFalse();
    });

    it('still works while the license is locked', function () {
        // Arrange
        $user = signInUser();
        $this->actingAs($user);
        TestLicense::remove($this->app);

        // Act
        $response = $this->postJson(SIGN_OUT);

        // Assert
        $response->assertNoContent();
    });
});

describe('signing up', function () {
    it('does not exist: administrators create users', function () {
        // Act
        $response = $this->postJson('/api/v1/auth/register', ['email' => 'new@example.com', 'password' => PASSWORD]);

        // Assert
        $response->assertNotFound();
    });
});
