<?php

namespace App\Actions\Identity;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The first platform super admin of an installation (owner decision D70).
 * Under row-level security only a super admin grants platform roles, so the
 * first one cannot be made at runtime: the owner makes it, and only while no
 * active super admin exists. Within one transaction users and
 * platform_user_roles lose FORCE for the write (a table owner then passes
 * their policies) and get it back; the table lock keeps every other session
 * out meanwhile, and a failure rolls the change back. The audit entry is the
 * new user's own (no organization). Without a password the account gets an
 * unusable one, and the operator sends a password reset link.
 */
final class CreateFirstSuperAdmin
{
    /** The owner's connection (migrations). */
    public const string CONNECTION = 'pgsql_migrations';

    public const string AUDIT_ACTION = 'platform.super_admin_created';

    private const array TABLES = ['users', 'platform_user_roles'];

    /**
     * @throws RuntimeException while an active super admin exists
     */
    public function handle(string $email, string $name, ?string $passwordHash = null): User
    {
        $database = DB::connection(self::CONNECTION);
        $email = mb_strtolower(trim($email));

        return $database->transaction(function () use ($database, $email, $name, $passwordHash): User {
            foreach (self::TABLES as $table) {
                $database->statement("ALTER TABLE {$table} NO FORCE ROW LEVEL SECURITY");
            }

            $exists = $database->table('platform_user_roles')
                ->join('roles', 'roles.id', '=', 'platform_user_roles.role_id')
                ->join('users', 'users.id', '=', 'platform_user_roles.user_id')
                ->where('roles.code', 'platform.super_admin')
                ->where('platform_user_roles.is_active', true)
                ->where('platform_user_roles.is_deleted', false)
                ->where('users.is_active', true)
                ->where('users.is_deleted', false)
                ->exists();
            if ($exists) {
                throw new RuntimeException('A platform super admin already exists; they invite other platform staff.');
            }

            $userId = $database->table('users')->where('email', $email)->value('id')
                ?? $database->table('users')->insertGetId([
                    'public_id' => strtolower((string) Str::ulid()),
                    'name' => $name,
                    'email' => $email,
                    'password' => $passwordHash ?? Hash::make(Str::random(64)),
                ]);
            $database->table('platform_user_roles')->insert([
                'user_id' => $userId,
                'role_id' => $database->table('roles')->where('code', 'platform.super_admin')->value('id'),
            ]);

            foreach (self::TABLES as $table) {
                $database->statement("ALTER TABLE {$table} FORCE ROW LEVEL SECURITY");
            }

            $database->select("select set_config('app.user_id', ?, true)", [(string) $userId]);
            $database->table('audit_logs')->insert([
                'actor_user_id' => $userId,
                'action' => self::AUDIT_ACTION,
                'subject_type' => 'users',
                'subject_id' => $userId,
            ]);

            return User::on(self::CONNECTION)->whereKey($userId)->firstOrFail();
        });
    }
}
