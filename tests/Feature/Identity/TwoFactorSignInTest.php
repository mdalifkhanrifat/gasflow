<?php

/**
 * TOTP two-factor sign-in and recovery codes through Fortify's JSON routes
 * (D58 Q1, D63), under row-level security: the challenge runs before anyone
 * is signed in.
 */

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\TestLicense;

const TWO_FACTOR_PASSWORD = 'correct horse battery staple';
const TWO_FACTOR_SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';
const TWO_FACTOR_CHALLENGE = '/api/v1/auth/two-factor-challenge';

/**
 * A user with confirmed two-factor and the given recovery codes, then the
 * runtime role for the requests.
 *
 * @param  list<string>  $recoveryCodes
 */
function twoFactorUser(array $recoveryCodes = ['first-code', 'second-code'], ?string $state = null): User
{
    $factory = User::factory()->state([
        'email' => 'rahim@example.com',
        'password' => TWO_FACTOR_PASSWORD,
        'two_factor_secret' => Fortify::currentEncrypter()->encrypt(TWO_FACTOR_SECRET),
        'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($recoveryCodes, JSON_THROW_ON_ERROR)),
        'two_factor_confirmed_at' => now(),
    ]);
    $user = ($state ? $factory->{$state}() : $factory)->create();
    useAppRole();

    return $user;
}

/**
 * The code an authenticator app shows now for the given secret.
 */
function currentTotp(string $secret = TWO_FACTOR_SECRET): string
{
    return app(Google2FA::class)->getCurrentOtp($secret);
}

/**
 * The password step of the sign-in, then a fresh request (production starts
 * the next request without the previous one's database context).
 */
function passwordStep(): void
{
    test()->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD])
        ->assertExactJson(['two_factor' => true]);
    nextRequest();
}

/**
 * The user's recovery codes as stored, read past row-level security.
 *
 * @return list<string>
 */
function storedRecoveryCodes(User $user): array
{
    DB::statement('reset role');
    $codes = DB::table('users')->where('id', $user->id)->value('two_factor_recovery_codes');

    return json_decode(Fortify::currentEncrypter()->decrypt($codes), true);
}

/**
 * A signed-in user who confirmed their password a moment ago.
 */
function confirmedUser(): User
{
    $user = User::factory()->create();
    useAppRole();
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    return $user;
}

/**
 * The second factor of the user's latest access session, read past row-level security.
 */
function latestSecondFactor(User $user): ?string
{
    DB::statement('reset role');

    return DB::table('access_sessions')->where('user_id', $user->id)->orderByDesc('id')->value('mfa_method');
}

/**
 * The user's remember token as stored, read past row-level security.
 */
function storedRememberToken(User $user): ?string
{
    DB::statement('reset role');

    return DB::table('users')->where('id', $user->id)->value('remember_token');
}

describe('signing in with two-factor', function () {
    it('asks for a code after the right password', function () {
        // Arrange
        twoFactorUser();

        // Act
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD]);

        // Assert
        $response->assertOk()->assertExactJson(['two_factor' => true]);
        expect(Auth::check())->toBeFalse();
    });

    it('does not ask for a code before the secret is confirmed', function () {
        // Arrange
        $user = twoFactorUser();
        DB::statement('reset role');
        DB::table('users')->where('id', $user->id)->update(['two_factor_confirmed_at' => null]);
        useAppRole();

        // Act
        $response = $this->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD]);

        // Assert
        $response->assertOk()->assertExactJson(['two_factor' => false]);
        expect(Auth::id())->toBe($user->id);
    });

    it('signs the user in with the current code', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertNoContent();
        expect(Auth::id())->toBe($user->id);
    });

    it('refuses a wrong code in Bangla', function () {
        // Arrange
        twoFactorUser();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => '000000']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['code' => 'যাচাই কোডটি ঠিক নয়।']);
        expect(Auth::check())->toBeFalse();
    });

    it('refuses a code that was already used', function () {
        // Arrange
        twoFactorUser();
        passwordStep();
        $code = currentTotp();
        $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => $code])->assertNoContent();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        nextRequest();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => $code]);

        // Assert
        $response->assertUnprocessable();
        expect(Auth::check())->toBeFalse();
    });

    it('refuses a code without the password step', function () {
        // Arrange
        twoFactorUser();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertUnprocessable();
        expect(Auth::check())->toBeFalse();
    });

    it('refuses a user who was suspended after the password step', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();
        DB::statement('reset role');
        $user->transitionTo('suspended', reason: 'Suspended between the two steps');
        useAppRole();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertUnprocessable();
        expect(Auth::check())->toBeFalse();
    });

    it('still works while the license is locked', function () {
        // Arrange
        twoFactorUser();
        passwordStep();
        TestLicense::remove($this->app);

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertNoContent();
    });
});

describe('signing in with a recovery code', function () {
    it('signs the user in', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'second-code']);

        // Assert
        $response->assertNoContent();
        expect(Auth::id())->toBe($user->id);
    });

    it('uses the code up and keeps the others', function () {
        // Arrange
        $user = twoFactorUser(['first-code', 'second-code', 'third-code']);
        passwordStep();

        // Act
        $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'second-code']);

        // Assert
        expect(storedRecoveryCodes($user))->toBe(['first-code', 'third-code']);
    });

    it('does not let the same code in again', function () {
        // Arrange
        twoFactorUser();
        passwordStep();
        $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'second-code'])->assertNoContent();
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        nextRequest();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'second-code']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['recovery_code' => 'রিকভারি কোডটি ঠিক নয়।']);
        expect(Auth::check())->toBeFalse();
    });

    it('refuses a wrong code and keeps every code', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'other-code']);

        // Assert
        $response->assertUnprocessable();
        expect(storedRecoveryCodes($user))->toBe(['first-code', 'second-code']);
    });
});

describe('a two-factor setting', function () {
    it('needs a recent password confirmation', function () {
        // Arrange
        $user = User::factory()->create();
        useAppRole();
        $this->actingAs($user);

        // Act
        $response = $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Assert
        $response->assertStatus(423)->assertExactJson([
            'message' => 'চালিয়ে যেতে আপনার পাসওয়ার্ড আবার দিন।',
            'reason' => 'password_confirmation_required',
        ]);
    });

    it('accepts the password as confirmation', function () {
        // Arrange
        $user = User::factory()->create(['password' => TWO_FACTOR_PASSWORD]);
        useAppRole();
        $this->actingAs($user);

        // Act
        $this->postJson('/api/v1/auth/user/confirm-password', ['password' => TWO_FACTOR_PASSWORD])->assertCreated();

        // Assert
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
    });

    it('refuses a wrong password as confirmation in Bangla', function () {
        // Arrange
        $user = User::factory()->create(['password' => TWO_FACTOR_PASSWORD]);
        useAppRole();
        $this->actingAs($user);

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirm-password', ['password' => 'wrong password']);

        // Assert
        $response->assertJsonValidationErrors(['password' => 'পাসওয়ার্ড ঠিক নয়।']);
    });
});

describe('turning two-factor on', function () {
    it('still works while the license is locked', function () {
        // Arrange
        $user = User::factory()->create(['password' => TWO_FACTOR_PASSWORD]);
        useAppRole();
        $this->actingAs($user);
        TestLicense::remove($this->app);
        $this->postJson('/api/v1/auth/user/confirm-password', ['password' => TWO_FACTOR_PASSWORD])->assertCreated();
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)]);

        // Assert
        $response->assertOk();
    });

    it('makes a secret and eight recovery codes, not yet confirmed', function () {
        // Arrange
        $user = confirmedUser();

        // Act
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();

        // Assert
        expect(storedRecoveryCodes($user))->toHaveCount(8)
            ->and(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeFalse();
    });

    it('shows the QR code and the secret for the authenticator app', function () {
        // Arrange
        confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Act
        $qr = $this->getJson('/api/v1/auth/user/two-factor-qr-code');
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key');

        // Assert
        $qr->assertOk()->assertJsonStructure(['svg', 'url']);
        $secret->assertOk()->assertJsonStructure(['secretKey']);
    });

    it('switches it on with the current code', function () {
        // Arrange
        $user = confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)]);

        // Assert
        $response->assertOk();
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeTrue();
    });

    it('refuses a wrong code in Bangla', function () {
        // Arrange
        confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => '000000']);

        // Assert
        $response->assertJsonValidationErrors(['code' => 'যাচাই কোডটি ঠিক নয়।']);
    });

    it('lists the recovery codes', function () {
        // Arrange
        confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Act
        $response = $this->getJson('/api/v1/auth/user/two-factor-recovery-codes');

        // Assert
        $response->assertOk()->assertJsonCount(8);
    });

    it('makes new recovery codes on request', function () {
        // Arrange
        $user = confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        $before = $this->getJson('/api/v1/auth/user/two-factor-recovery-codes')->json();

        // Act
        $this->postJson('/api/v1/auth/user/two-factor-recovery-codes')->assertOk();

        // Assert
        expect(array_intersect(storedRecoveryCodes($user), $before))->toBe([]);
    });

    it('asks for a first code again after a new secret', function () {
        // Arrange
        $user = twoFactorUser();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        // Act
        $this->postJson('/api/v1/auth/user/two-factor-authentication', ['force' => true])->assertOk();

        // Assert
        DB::statement('reset role');
        $row = DB::table('users')->where('id', $user->id)->first();
        expect($row->mfa_enabled)->toBeFalse()
            ->and(Fortify::currentEncrypter()->decrypt($row->two_factor_secret))->not->toBe(TWO_FACTOR_SECRET);
    });

    it('keeps a confirmed secret when asked again without force', function () {
        // Arrange
        $user = twoFactorUser();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        // Act
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();

        // Assert
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeTrue();
    });

    it('can be turned off again', function () {
        // Arrange
        $user = confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');

        // Act
        $this->deleteJson('/api/v1/auth/user/two-factor-authentication')->assertOk();

        // Assert
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $user->id)->value('two_factor_secret'))->toBeNull();
    });
});

describe('limits on two-factor codes', function () {
    it('stop the challenge after five attempts a minute, even with the right code', function () {
        // Arrange
        $this->freezeTime();
        twoFactorUser();
        passwordStep();
        foreach (range(1, 5) as $attempt) {
            $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => '000000']);
        }
        app()->setLocale('en'); // a new request starts with the configured locale, not the last one's

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertTooManyRequests()->assertJson(['message' => 'অনেকবার চেষ্টা হয়েছে। 60 সেকেন্ড পরে আবার চেষ্টা করুন।']);
        expect(Auth::check())->toBeFalse();
    });

    it('count the attempts of each pending sign-in apart', function () {
        // Arrange
        twoFactorUser();
        passwordStep();
        foreach (range(1, 5) as $attempt) {
            $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => '000000']);
        }
        DB::statement('reset role');
        $other = User::factory()->create([
            'email' => 'karim@example.com',
            'password' => TWO_FACTOR_PASSWORD,
            'two_factor_secret' => Fortify::currentEncrypter()->encrypt(TWO_FACTOR_SECRET),
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt('[]'),
            'two_factor_confirmed_at' => now(),
        ]);
        useAppRole();
        $this->postJson('/api/v1/auth/login', ['email' => 'karim@example.com', 'password' => TWO_FACTOR_PASSWORD]);
        nextRequest();

        // Act
        $response = $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()]);

        // Assert
        $response->assertNoContent();
        expect(Auth::id())->toBe($other->id);
    });

    it('stop the enrolment confirmation after five wrong codes a minute', function () {
        // Arrange
        confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');
        foreach (range(1, 5) as $attempt) {
            $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => '000000']);
        }

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)]);

        // Assert
        $response->assertTooManyRequests()->assertJsonValidationErrors(['code']);
    });

    it('let a right enrolment code clear the wrong ones', function () {
        // Arrange
        $user = confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');
        foreach (range(1, 4) as $attempt) {
            $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => '000000']);
        }

        // Act
        $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)])->assertOk();

        // Assert
        expect(RateLimiter::attempts("two-factor-confirm:{$user->id}"))->toBe(0);
    });
});

describe('the access session of a sign-in (D63)', function () {
    it('records a TOTP code', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()])->assertNoContent();

        // Assert
        expect(latestSecondFactor($user))->toBe('totp');
    });

    it('records a recovery code', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'first-code'])->assertNoContent();

        // Assert
        expect(latestSecondFactor($user))->toBe('recovery_code');
    });

    it('records none for a sign-in with the password alone', function () {
        // Arrange
        $user = User::factory()->create(['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD]);
        useAppRole();

        // Act
        $this->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD])->assertOk();

        // Assert
        expect(latestSecondFactor($user))->toBeNull();
    });

    it('records TOTP once two-factor is confirmed during the session', function () {
        // Arrange
        $user = User::factory()->create(['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD]);
        useAppRole();
        $this->postJson('/api/v1/auth/login', ['email' => 'rahim@example.com', 'password' => TWO_FACTOR_PASSWORD])->assertOk();
        nextRequest();
        $this->postJson('/api/v1/auth/user/confirm-password', ['password' => TWO_FACTOR_PASSWORD])->assertCreated();
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');

        // Act
        $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)])->assertOk();

        // Assert
        expect(latestSecondFactor($user))->toBe('totp');
    });

    it('keeps the first record when two-factor is set up again in the session', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();
        $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'first-code'])->assertNoContent();
        nextRequest();
        $this->withSession(['auth.password_confirmed_at' => time()]);
        $this->deleteJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');

        // Act
        $response = $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)]);

        // Assert
        $response->assertOk();
        expect(latestSecondFactor($user))->toBe('recovery_code');
    });
});

describe('the remember-me token (D63)', function () {
    it('is renewed when two-factor is switched on', function () {
        // Arrange
        $user = confirmedUser();
        DB::statement('reset role');
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'from-before']);
        useAppRole();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');

        // Act
        $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)])->assertOk();

        // Assert
        expect(storedRememberToken($user))->not->toBe('from-before')->toHaveLength(60);
    });

    it('is renewed when two-factor is switched off', function () {
        // Arrange
        $user = confirmedUser();
        $this->postJson('/api/v1/auth/user/two-factor-authentication');
        DB::statement('reset role');
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'from-before']);
        useAppRole();

        // Act
        $this->deleteJson('/api/v1/auth/user/two-factor-authentication')->assertOk();

        // Assert
        expect(storedRememberToken($user))->not->toBe('from-before')->toHaveLength(60);
    });

    it('stays when only a secret is made', function () {
        // Arrange
        $user = confirmedUser();
        DB::statement('reset role');
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'from-before']);
        useAppRole();

        // Act
        $this->postJson('/api/v1/auth/user/two-factor-authentication')->assertOk();

        // Assert
        expect(storedRememberToken($user))->toBe('from-before');
    });
});

describe('the audit log of two-factor (D63)', function () {
    it('records each step without an organization', function (Closure $steps, string $action) {
        // Arrange
        $user = twoFactorUser();

        // Act
        $steps->call($this, $user);

        // Assert
        DB::statement('reset role');
        $entry = DB::table('audit_logs')->where(['subject_type' => 'users', 'subject_id' => $user->id, 'action' => $action])->first();
        expect($entry)->not->toBeNull()
            ->and([$entry->organization_id, $entry->actor_user_id])->toBe([null, $user->id])
            ->and($entry->ip_address)->toBe('127.0.0.1');
    })->with([
        'a failed challenge' => [function () {
            passwordStep();
            $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => '000000'])->assertUnprocessable();
        }, 'mfa.challenge_failed'],
        'a used recovery code' => [function () {
            passwordStep();
            $this->postJson(TWO_FACTOR_CHALLENGE, ['recovery_code' => 'first-code'])->assertNoContent();
        }, 'mfa.recovery_code_used'],
        'new recovery codes' => [function (User $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
            $this->postJson('/api/v1/auth/user/two-factor-recovery-codes')->assertOk();
        }, 'mfa.recovery_codes_regenerated'],
        'switching off' => [function (User $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
            $this->deleteJson('/api/v1/auth/user/two-factor-authentication')->assertOk();
        }, 'mfa.disabled'],
        'switching on' => [function (User $user) {
            $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
            $this->postJson('/api/v1/auth/user/two-factor-authentication', ['force' => true])->assertOk();
            $secret = $this->getJson('/api/v1/auth/user/two-factor-secret-key')->json('secretKey');
            $this->postJson('/api/v1/auth/user/confirmed-two-factor-authentication', ['code' => currentTotp($secret)])->assertOk();
        }, 'mfa.enabled'],
    ]);

    it('records nothing for a sign-in with the right code', function () {
        // Arrange
        $user = twoFactorUser();
        passwordStep();

        // Act
        $this->postJson(TWO_FACTOR_CHALLENGE, ['code' => currentTotp()])->assertNoContent();

        // Assert
        DB::statement('reset role');
        expect(DB::table('audit_logs')->where('subject_id', $user->id)->where('subject_type', 'users')->count())->toBe(0);
    });
});
