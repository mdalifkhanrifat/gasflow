<?php

/**
 * The first platform super admin of an installation (D70): made by the owner
 * only while none is active, with FORCE given back, an audit entry of their
 * own, and a password reset link from the command. Every test runs inside a
 * rolled-back transaction of the owner's connection.
 */

use App\Actions\Identity\CreateFirstSuperAdmin;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = DB::connection(CreateFirstSuperAdmin::CONNECTION);
    $this->owner->beginTransaction();
});

afterEach(function () {
    $this->owner->rollBack();
});

/**
 * Switches off the committed fixture super admin inside the owner's transaction.
 */
function withoutSuperAdmin(Connection $owner): void
{
    $owner->statement('ALTER TABLE platform_user_roles NO FORCE ROW LEVEL SECURITY');
    $owner->table('platform_user_roles')->update(['is_active' => false]);
    $owner->statement('ALTER TABLE platform_user_roles FORCE ROW LEVEL SECURITY');
}

/**
 * @return array<string, mixed>
 */
function ownerSees(Connection $owner, string $table, string $column, int $value): array
{
    $owner->statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
    $row = (array) $owner->table($table)->where($column, $value)->first();
    $owner->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");

    return $row;
}

describe('the first super admin', function () {
    it('is made with the platform role when none is active', function () {
        // Arrange
        withoutSuperAdmin($this->owner);

        // Act
        $user = app(CreateFirstSuperAdmin::class)->handle('Founder@Example.test', 'Founder');

        // Assert
        $role = ownerSees($this->owner, 'platform_user_roles', 'user_id', $user->id);
        expect([$user->email, $user->name, $role['is_active']])->toBe(['founder@example.test', 'Founder', true])
            ->and($this->owner->table('roles')->where('id', $role['role_id'])->value('code'))->toBe('platform.super_admin');
    });

    it('is refused while a super admin is active', function () {
        // Act & Assert
        expect(fn () => app(CreateFirstSuperAdmin::class)->handle('second@example.test', 'Second'))
            ->toThrow(RuntimeException::class, 'A platform super admin already exists');
    });

    it('gives FORCE back to both tables', function () {
        // Arrange
        withoutSuperAdmin($this->owner);

        // Act
        app(CreateFirstSuperAdmin::class)->handle('founder@example.test', 'Founder');

        // Assert
        expect($this->owner->table('pg_class')->whereIn('relname', ['users', 'platform_user_roles'])->pluck('relforcerowsecurity')->all())
            ->toBe([true, true]);
    });

    it('leaves FORCE on when refused', function () {
        // Act
        try {
            app(CreateFirstSuperAdmin::class)->handle('second@example.test', 'Second');
        } catch (RuntimeException) {
        }

        // Assert
        expect($this->owner->table('pg_class')->whereIn('relname', ['users', 'platform_user_roles'])->pluck('relforcerowsecurity')->all())
            ->toBe([true, true]);
    });

    it('takes an existing account of the email', function () {
        // Arrange
        withoutSuperAdmin($this->owner);
        $this->owner->statement('ALTER TABLE users NO FORCE ROW LEVEL SECURITY');
        $existingId = $this->owner->table('users')->insertGetId([
            'public_id' => strtolower((string) Str::ulid()), 'name' => 'Already here', 'email' => 'founder@example.test', 'password' => 'x',
        ]);
        $this->owner->statement('ALTER TABLE users FORCE ROW LEVEL SECURITY');

        // Act
        $user = app(CreateFirstSuperAdmin::class)->handle('founder@example.test', 'Founder');

        // Assert
        expect([$user->id, $user->name])->toBe([$existingId, 'Already here']);
    });

    it('writes an audit entry of its own', function () {
        // Arrange
        withoutSuperAdmin($this->owner);

        // Act
        $user = app(CreateFirstSuperAdmin::class)->handle('founder@example.test', 'Founder');

        // Assert
        $entry = $this->owner->table('audit_logs')->where('action', CreateFirstSuperAdmin::AUDIT_ACTION)->first();
        expect([$entry?->actor_user_id, $entry?->subject_id, $entry?->organization_id])->toBe([$user->id, $user->id, null]);
    });

    it('keeps a given password hash', function () {
        // Arrange
        withoutSuperAdmin($this->owner);

        // Act
        $user = app(CreateFirstSuperAdmin::class)->handle('founder@example.test', 'Founder', Hash::make('Known!2026'));

        // Assert
        expect(Hash::check('Known!2026', $user->password))->toBeTrue();
    });
});

describe('the command', function () {
    it('sends the new super admin a password link', function () {
        // Arrange
        Notification::fake();
        withoutSuperAdmin($this->owner);

        // Act
        $this->artisan('identity:create-super-admin', ['email' => 'founder@example.test', '--name' => 'Founder'])->assertSuccessful();

        // Assert
        Notification::assertSentTo(User::on(CreateFirstSuperAdmin::CONNECTION)->where('email', 'founder@example.test')->firstOrFail(), ResetPassword::class);
    });

    it('says why it refuses while a super admin is active', function () {
        // Act & Assert
        $this->artisan('identity:create-super-admin', ['email' => 'second@example.test', '--name' => 'Second'])
            ->expectsOutputToContain('A platform super admin already exists')
            ->assertFailed();
    });

    it('refuses what is not an email', function () {
        // Act & Assert
        $this->artisan('identity:create-super-admin', ['email' => 'not-an-email', '--name' => 'X'])->assertFailed();
    });
});
