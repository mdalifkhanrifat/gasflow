<?php

/**
 * The user provider under row-level security (owner decision D59, design
 * V7.27): Laravel reads and writes a user before anyone is signed in, so each
 * step runs as that user. Every test calls the provider as the runtime role
 * without a context, like a sign-in request.
 */

use App\Models\User;
use App\Services\Identity\RowLevelSecurityUserProvider;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

function userProvider(): UserProvider
{
    return Auth::createUserProvider('users');
}

/**
 * The context user the database sees right now.
 */
function contextUser(): string
{
    return (string) DB::scalar("select current_setting('app.user_id', true)");
}

beforeEach(function () {
    $this->user = User::factory()->create([
        'email' => 'rahim@example.com',
        'password' => 'correct horse battery staple',
        'remember_token' => 'remember-me-token',
    ]);
    useAppRole();
});

describe('the users provider', function () {
    it('is the row-level security provider', function () {
        // Act
        $provider = userProvider();

        // Assert
        expect($provider)->toBeInstanceOf(RowLevelSecurityUserProvider::class);
    });
});

describe('finding a user by email', function () {
    it('finds the user in any spelling without a context', function () {
        // Act
        $found = userProvider()->retrieveByCredentials(['email' => ' Rahim@Example.com ', 'password' => 'ignored']);

        // Assert
        expect($found?->id)->toBe($this->user->id);
    });

    it('leaves no context user behind', function () {
        // Act
        userProvider()->retrieveByCredentials(['email' => 'rahim@example.com']);

        // Assert
        expect(contextUser())->toBe('');
    });

    it('finds nobody for an unknown email', function () {
        // Act
        $found = userProvider()->retrieveByCredentials(['email' => 'karim@example.com']);

        // Assert
        expect($found)->toBeNull();
    });

    it('finds nobody without an email', function () {
        // Act
        $found = userProvider()->retrieveByCredentials(['name' => 'Rahim']);

        // Assert
        expect($found)->toBeNull();
    });

    it('lets the password be checked against the user\'s own row', function () {
        // Arrange
        $found = userProvider()->retrieveByCredentials(['email' => 'rahim@example.com']);

        // Act
        $valid = userProvider()->validateCredentials($found, ['password' => 'correct horse battery staple']);

        // Assert
        expect($valid)->toBeTrue();
    });
});

describe('loading the signed-in user', function () {
    it('loads the user of the session by id', function () {
        // Act
        $found = userProvider()->retrieveById($this->user->id);

        // Assert
        expect([$found?->id, contextUser()])->toBe([$this->user->id, '']);
    });

    it('loads the user of a remember-me cookie with the right token', function () {
        // Act
        $found = userProvider()->retrieveByToken($this->user->id, 'remember-me-token');

        // Assert
        expect($found?->id)->toBe($this->user->id);
    });

    it('refuses a remember-me cookie with another token', function () {
        // Act
        $found = userProvider()->retrieveByToken($this->user->id, 'forged-token');

        // Assert
        expect($found)->toBeNull();
    });

    it('loads nobody for an id that is not a number', function () {
        // Act
        $found = userProvider()->retrieveById('1 or true');

        // Assert
        expect($found)->toBeNull();
    });
});

describe('saving during sign-in', function () {
    it('stores a new remember-me token', function () {
        // Arrange
        $user = userProvider()->retrieveById($this->user->id);

        // Act
        userProvider()->updateRememberToken($user, 'new-remember-token');

        // Assert
        DB::statement('reset role');
        expect(DB::table('users')->where('id', $this->user->id)->value('remember_token'))->toBe('new-remember-token');
    });

    it('stores a rehashed password', function () {
        // Arrange
        $user = userProvider()->retrieveById($this->user->id);
        $before = $user->getAuthPassword();

        // Act
        userProvider()->rehashPasswordIfRequired($user, ['password' => 'correct horse battery staple'], force: true);

        // Assert
        DB::statement('reset role');
        $stored = DB::table('users')->where('id', $this->user->id)->value('password');
        expect($stored)->not->toBe($before)
            ->and(Hash::check('correct horse battery staple', $stored))->toBeTrue();
    });
});
