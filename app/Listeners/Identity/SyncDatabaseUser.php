<?php

namespace App\Listeners\Identity;

use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\ConnectionInterface;

/**
 * A request that signs a user in or out changes who the database sees for the
 * rest of that request: LifecycleContext set app.user_id when the request
 * started (D59, design V7.27).
 */
final class SyncDatabaseUser
{
    public function __construct(
        private readonly DatabaseContext $context,
        private readonly ConnectionInterface $connection,
    ) {}

    public function handle(Login|Logout $event): void
    {
        $userId = $event instanceof Login ? $event->user->getAuthIdentifier() : null;

        $this->context->set('user_id', is_int($userId) || is_string($userId) ? $userId : null);

        if ($this->connection->transactionLevel() > 0) {
            $this->context->apply();
        }
    }
}
