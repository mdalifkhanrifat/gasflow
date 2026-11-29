<?php

/**
 * Migration group 2 (identity): the users table in the lifecycle standard
 * (design 02 §1, V7.7, V7.13) and the User model on top of it.
 */

use App\Exceptions\Lifecycle\LifecycleViolation;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

describe('users table', function () {
    it('is an identity master record whose rows are hidden, never removed', function () {
        // Arrange: migration group 2 has run

        // Act
        $entity = DB::table('lifecycle_entities')->where('entity_name', 'users')->first();

        // Assert
        expect([$entity->module, $entity->record_class, $entity->soft_delete_policy, $entity->hard_delete_policy])
            ->toBe(['identity', 'master', 'allowed', 'forbidden']);
    });

    it('keeps microseconds in every timestamp, like the design', function () {
        // Arrange: Schema::defaultTimePrecision(null) in AppServiceProvider

        // Act
        $precisions = DB::table('information_schema.columns')
            ->where('table_name', 'users')
            ->where('data_type', 'timestamp with time zone')
            ->pluck('datetime_precision')
            ->unique()
            ->all();

        // Assert
        expect($precisions)->toBe([6]);
    });

    it('knows the four user statuses', function () {
        // Arrange: migration group 2 has run

        // Act
        $codes = DB::table('status_definitions')->where('entity_name', 'users')->orderBy('sort_order')->pluck('code')->all();

        // Assert
        expect($codes)->toBe(['active', 'invited', 'suspended', 'closed']);
    });
});

describe('a new user', function () {
    it('starts active, with a public id', function () {
        // Arrange
        $user = User::factory()->make();

        // Act
        $user->save();

        // Assert
        expect($user->status)->toBe('active')
            ->and($user->is_active)->toBeTrue()
            ->and(Str::isUlid($user->public_id))->toBeTrue();
    });
});

describe('user email (D59)', function () {
    it('is stored trimmed and in lower case by the model', function () {
        // Arrange
        $user = User::factory()->make(['email' => '  Rahim@Example.COM ']);

        // Act
        $user->save();

        // Assert
        expect(DB::table('users')->where('id', $user->id)->value('email'))->toBe('rahim@example.com');
    });

    it('is refused by the database in any other case', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $user->id)->update(['email' => 'Rahim@example.com']))
            ->toThrow(QueryException::class, 'ck_users_email_lower_case');
    });

    it('cannot open a second account in another spelling', function () {
        // Arrange
        User::factory()->create(['email' => 'rahim@example.com']);

        // Act & Assert
        expect(fn () => User::factory()->create(['email' => 'RAHIM@example.com']))
            ->toThrow(QueryException::class, 'users_email_unique');
    });
});

describe('user factory states', function () {
    it('makes an invited user with an unverified email', function () {
        // Arrange
        $factory = User::factory()->invited();

        // Act
        $user = $factory->create();

        // Assert
        expect([$user->status, $user->email_verified_at])->toBe(['invited', null]);
    });

    it('makes a suspended user that is inactive', function () {
        // Arrange
        $factory = User::factory()->suspended();

        // Act
        $user = $factory->create();

        // Assert
        expect([$user->status, $user->is_active])->toBe(['suspended', false]);
    });

    it('makes a closed user that is inactive', function () {
        // Arrange
        $factory = User::factory()->closed();

        // Act
        $user = $factory->create();

        // Assert
        expect([$user->fresh()->status, $user->fresh()->is_active])->toBe(['closed', false]);
    });

    it('makes a user with a preferred language', function () {
        // Arrange
        $factory = User::factory()->locale('en');

        // Act
        $user = $factory->create();

        // Assert
        expect($user->fresh()->locale)->toBe('en');
    });
});

describe('status changes', function () {
    it('makes a suspended user inactive', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        $user->transitionTo('suspended', reason: 'Unpaid invoices');

        // Assert
        expect($user->status)->toBe('suspended')
            ->and($user->is_active)->toBeFalse();
    });

    it('refuses a status that is not in the catalogue', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => $user->transitionTo('banned'))->toThrow(LifecycleViolation::class);
    });
});

describe('deleting a user', function () {
    it('hides the user from normal queries', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        $user->delete();

        // Assert
        expect(User::find($user->id))->toBeNull()
            ->and(User::withTrashed()->find($user->id)?->is_deleted)->toBeTrue();
    });

    it('keeps the row even when it is force deleted', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        $user->forceDelete();

        // Assert
        expect(DB::table('users')->where('id', $user->id)->value('is_deleted'))->toBeTrue();
    });
});

describe('activity trail', function () {
    it('never records the password or the remember token', function () {
        // Arrange
        $user = User::factory()->make(['password' => 'correct horse battery staple']);

        // Act
        $user->save();

        // Assert
        $values = json_decode((string) DB::table('data_change_logs')
            ->where(['entity_name' => 'users', 'record_key' => (string) $user->id, 'operation' => 'insert'])
            ->value('new_values'), true);
        expect([$values['password'], $values['remember_token'], $values['email']])
            ->toBe(['[redacted]', '[redacted]', $user->email]);
    });

    it('never records the two-factor secret or the recovery codes', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => 'codes']);

        // Assert
        $values = json_decode((string) DB::table('data_change_logs')
            ->where(['entity_name' => 'users', 'record_key' => (string) $user->id, 'operation' => 'update'])
            ->value('new_values'), true);
        expect([$values['two_factor_secret'], $values['two_factor_recovery_codes']])->toBe(['[redacted]', '[redacted]']);
    });
});

describe('two-factor columns (D63)', function () {
    it('shows two-factor as off until the secret is confirmed', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => 'codes']);

        // Assert
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeFalse();
    });

    it('shows two-factor as on once the secret is confirmed', function () {
        // Arrange
        $user = User::factory()->create();

        // Act
        DB::table('users')->where('id', $user->id)
            ->update(['two_factor_secret' => 'secret', 'two_factor_recovery_codes' => 'codes', 'two_factor_confirmed_at' => now()]);

        // Assert
        expect(DB::table('users')->where('id', $user->id)->value('mfa_enabled'))->toBeTrue();
    });

    it('cannot be switched on by writing the flag itself', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $user->id)->update(['mfa_enabled' => true]))
            ->toThrow(QueryException::class, 'can only be updated to DEFAULT');
    });

    it('refuses a confirmation without a secret', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $user->id)->update(['two_factor_confirmed_at' => now()]))
            ->toThrow(QueryException::class, 'ck_users_two_factor_confirmed_secret');
    });

    it('refuses a secret without recovery codes', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $user->id)->update(['two_factor_secret' => 'secret']))
            ->toThrow(QueryException::class, 'ck_users_two_factor_recovery_codes');
    });

    it('refuses recovery codes without a secret', function () {
        // Arrange
        $user = User::factory()->create();

        // Act & Assert
        expect(fn () => DB::table('users')->where('id', $user->id)->update(['two_factor_recovery_codes' => 'codes']))
            ->toThrow(QueryException::class, 'ck_users_two_factor_recovery_codes');
    });
});
