<?php

namespace App\Services\Identity;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;

/**
 * Expires idle access sessions (decision D74, design V7.38). The idle time
 * is read here only, so a setting stored elsewhere later (the Settings page)
 * changes one place; the database sweep expire_idle_access_sessions() runs
 * as an integrity task across every organization and refuses less than 15
 * minutes.
 */
final readonly class IdleSessions
{
    public function __construct(
        private ConnectionInterface $connection,
        private Repository $config,
    ) {}

    public function minutes(): int
    {
        $minutes = $this->config->get('identity.idle_session_minutes');

        return is_numeric($minutes) ? (int) $minutes : 120;
    }

    /**
     * @return int how many sessions expired
     */
    public function expire(?int $minutes = null): int
    {
        $expired = $this->connection->scalar(
            'select expire_idle_access_sessions(make_interval(mins => ?))',
            [$minutes ?? $this->minutes()],
        );

        return is_numeric($expired) ? (int) $expired : 0;
    }
}
