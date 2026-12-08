<?php

namespace App\Console\Commands\Identity;

use App\Services\Identity\IdleSessions;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;

/**
 * Expires every access session idle for longer than the configured time
 * (D74, V7.38). The scheduler runs it every five minutes; an operator may
 * run it with a longer or shorter time (15 minutes at the least).
 */
final class ExpireIdleSessionsCommand extends Command
{
    protected $signature = 'identity:expire-idle-sessions
        {--minutes= : Idle minutes after which a session expires (default: identity.idle_session_minutes)}';

    protected $description = 'Expire the access sessions that have been idle for too long';

    public function handle(IdleSessions $sessions): int
    {
        $option = $this->option('minutes');

        if ($option !== null && ! ctype_digit($option)) {
            $this->components->error('--minutes must be a whole number of minutes.');

            return self::FAILURE;
        }

        $minutes = $option === null ? $sessions->minutes() : (int) $option;

        try {
            $expired = $sessions->expire($minutes);
        } catch (QueryException $exception) {
            $this->components->error($this->firstLine($exception));

            return self::FAILURE;
        }

        $this->components->info("{$expired} access session(s) idle for more than {$minutes} minutes expired.");

        return self::SUCCESS;
    }

    private function firstLine(QueryException $exception): string
    {
        $message = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        return trim((string) preg_replace('~^SQLSTATE\[\w+\]: [^:]+: \d+ ERROR:\s*~', '', strtok($message, "\n") ?: $message));
    }
}
