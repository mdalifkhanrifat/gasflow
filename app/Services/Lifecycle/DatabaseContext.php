<?php

namespace App\Services\Lifecycle;

use Closure;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;

/**
 * The request-scoped values the database triggers read (app.user_id,
 * app.organization_id, ...), applied transaction-locally with set_config(..., true),
 * so they disappear at COMMIT / ROLLBACK and never leak to the next request or job.
 *
 * HTTP requests get it through the LifecycleContext middleware. Queued jobs and
 * console commands call run() with the values of the request that started them.
 *
 * app.maintenance_override can never be set from here (design 04, maintenance contract).
 */
final class DatabaseContext
{
    /**
     * The only keys the app may set (each becomes app.<key>).
     *
     * @var list<string>
     */
    public const array KEYS = [
        'user_id', 'organization_id', 'lifecycle_reason',
        'session_id', 'device_id', 'request_id', 'client_type', 'device_kind',
        'ip', 'ip_country', 'ip_city', 'geo_lat', 'geo_lon', 'geo_accuracy_m', 'geo_source',
    ];

    /** @var array<string, string> */
    private array $values = [];

    public function __construct(private readonly ConnectionInterface $connection) {}

    public function set(string $key, string|int|float|null $value): self
    {
        self::assertKey($key);

        $this->values[$key] = $value === null ? '' : (string) $value;

        return $this;
    }

    /**
     * The value set for a key, or null when it is empty or not set.
     */
    public function get(string $key): ?string
    {
        self::assertKey($key);

        $value = $this->values[$key] ?? '';

        return $value === '' ? null : $value;
    }

    /**
     * Set one value and write it at once, local to the current transaction
     * (a value only known inside the request's transaction, such as the
     * organization resolved from the user's memberships).
     */
    public function put(string $key, string|int|float|null $value): void
    {
        $this->set($key, $value);
        $this->write([$key => $this->values[$key]]);
    }

    /**
     * @param  array<string, string|int|float|null>  $values
     */
    public function merge(array $values): self
    {
        foreach ($values as $key => $value) {
            $this->set($key, $value);
        }

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function values(): array
    {
        return $this->values;
    }

    /**
     * Write every value with one statement, local to the current transaction.
     */
    public function apply(): void
    {
        $this->write($this->values);
    }

    /**
     * Run a callback with some values in place of the current ones, then put
     * the current ones back (sign-in reads a user as that user before anyone
     * is signed in). Runs in a transaction, or a savepoint inside one.
     *
     * @template TResult
     *
     * @param  array<string, string|int|float|null>  $values
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function temporarily(array $values, Closure $callback): mixed
    {
        array_map(self::assertKey(...), array_keys($values));

        return $this->connection->transaction(function () use ($values, $callback) {
            $current = [];
            foreach (array_keys($values) as $key) {
                $current[$key] = (string) $this->connection->scalar('select current_setting(?, true)', ["app.{$key}"]);
            }

            $this->write(array_map(fn ($value) => $value === null ? '' : (string) $value, $values));

            try {
                return $callback();
            } finally {
                $this->write($current);
            }
        });
    }

    /**
     * Write the values with one statement, local to the current transaction.
     *
     * @param  array<string, string>  $values
     */
    private function write(array $values): void
    {
        if ($values === []) {
            return;
        }

        $calls = implode(', ', array_fill(0, count($values), 'set_config(?, ?, true)'));
        $bindings = [];
        foreach ($values as $key => $value) {
            $bindings[] = "app.{$key}";
            $bindings[] = $value;
        }

        $this->connection->select("select {$calls}", $bindings);
    }

    private static function assertKey(string $key): void
    {
        if (! in_array($key, self::KEYS, true)) {
            throw new InvalidArgumentException("The database context key [{$key}] cannot be set by the application.");
        }
    }

    /**
     * Run a callback in one transaction with these values applied (queued jobs,
     * console commands). Commits when the callback returns, rolls back when it throws.
     *
     * @template TResult
     *
     * @param  array<string, string|int|float|null>  $values
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function run(array $values, Closure $callback): mixed
    {
        $this->merge($values);

        return $this->connection->transaction(function () use ($callback) {
            $this->apply();

            return $callback();
        });
    }
}
