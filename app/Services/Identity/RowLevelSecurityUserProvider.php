<?php

namespace App\Services\Identity;

use App\Services\Lifecycle\DatabaseContext;
use Closure;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\ConnectionInterface;
use SensitiveParameter;

/**
 * Laravel's Eloquent user provider under row-level security (owner decision
 * D59, design V7.27). The users policy shows a user to that user, but Laravel
 * reads and writes the user before anyone is signed in: at sign-in, password
 * reset, on every request from the session or the remember-me cookie, and when
 * it saves the remember token or a rehashed password. Each of those runs here
 * as that user for that one step (DatabaseContext::temporarily()).
 *
 * An email is turned into the user's id by auth_user_id_for_email(), the one
 * lookup that reads across the policy; it returns nothing else, so the
 * password hash is only read from the user's own row.
 */
final class RowLevelSecurityUserProvider extends EloquentUserProvider
{
    public function __construct(
        Hasher $hasher,
        string $model,
        private readonly DatabaseContext $context,
        private readonly ConnectionInterface $connection,
    ) {
        parent::__construct($hasher, $model);
    }

    /**
     * @param  mixed  $identifier
     */
    public function retrieveById($identifier)
    {
        return $this->asUser($identifier, fn () => parent::retrieveById($identifier));
    }

    /**
     * @param  mixed  $identifier
     * @param  string  $token
     */
    public function retrieveByToken($identifier, #[SensitiveParameter] $token)
    {
        return $this->asUser($identifier, fn () => parent::retrieveByToken($identifier, $token));
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function retrieveByCredentials(#[SensitiveParameter] array $credentials)
    {
        if (! is_string($credentials['email'] ?? null)) {
            return null;
        }

        $credentials['email'] = mb_strtolower(trim($credentials['email']));
        $userId = $this->connection->scalar('select auth_user_id_for_email(?)', [$credentials['email']]);

        return $this->asUser($userId, fn () => parent::retrieveByCredentials($credentials));
    }

    /**
     * @param  string  $token
     */
    public function updateRememberToken(Authenticatable $user, #[SensitiveParameter] $token)
    {
        $this->asUser($user->getAuthIdentifier(), fn () => parent::updateRememberToken($user, $token));
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false)
    {
        $this->asUser($user->getAuthIdentifier(), fn () => parent::rehashPasswordIfRequired($user, $credentials, $force));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult|null
     */
    private function asUser(mixed $userId, Closure $callback): mixed
    {
        if (! is_int($userId) && ! (is_string($userId) && ctype_digit($userId))) {
            return null;
        }

        return $this->context->temporarily(['user_id' => $userId], $callback);
    }
}
