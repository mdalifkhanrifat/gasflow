<?php

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshPostgresDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshPostgresDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Set request context values for the current test transaction, the same
 * values Laravel sets per request (app.user_id, app.organization_id, ...).
 * Another connection (the operator's) gets them for its own transaction.
 *
 * @param  array<string, scalar>  $values  keys without the "app." prefix
 */
function setDatabaseContext(array $values, ?ConnectionInterface $connection = null): void
{
    foreach ($values as $key => $value) {
        ($connection ?? DB::connection())->select('select set_config(?, ?, true)', ["app.{$key}", (string) $value]);
    }
}

/**
 * The state a new request starts with in production (a fresh PHP process and
 * transaction): the test keeps one application and one database transaction,
 * so the previous request's context would otherwise still be there.
 */
function nextRequest(): void
{
    app()->forgetScopedInstances();
    setDatabaseContext(['user_id' => '', 'session_id' => '']);
}

/**
 * Switch the current test transaction to the real runtime role, gasflow_app:
 * no BYPASSRLS, so row-level security and its organization context apply.
 * The suite itself connects as gasflow_test, which bypasses the policies to
 * arrange rows of several organizations. Ends with the test's transaction.
 */
function useAppRole(): void
{
    DB::statement('SET LOCAL ROLE gasflow_app');
}

/**
 * The committed platform super admin of the test database (fixture migration
 * 9999_12_31_000004), found the way sign-in finds a user, so any role can ask.
 */
function fixturePlatformAdminId(): int
{
    return (int) DB::scalar('select auth_user_id_for_email(?)', ['platform-admin@fixture.test']);
}

/**
 * Another connection (the operator's) acts as the fixture super admin: under
 * row-level security only a super admin creates organizations and users (D59).
 */
function actAsPlatformAdmin(ConnectionInterface $connection): void
{
    setDatabaseContext(['user_id' => fixturePlatformAdminId()], $connection);
}

/**
 * An organization written on another connection (the operator's) by the
 * fixture super admin, and that connection's transaction switched to its
 * context: under row-level security the operator, too, writes tenant rows only
 * inside an organization.
 */
function operatorOrganization(ConnectionInterface $connection): int
{
    actAsPlatformAdmin($connection);
    $organizationId = (int) $connection->table('organizations')->insertGetId([
        'public_id' => strtolower((string) Str::ulid()),
        'code' => 'OPS-'.strtoupper(Str::random(6)),
        'name' => 'Operator test organization',
        'organization_type' => 'management',
    ]);
    setDatabaseContext(['organization_id' => $organizationId], $connection);

    return $organizationId;
}

/**
 * A building of the organization written on the operator's connection. The
 * operator holds no building.create, so it is registered with the maintenance
 * override, which is off again afterwards (V7.44).
 */
function operatorBuilding(ConnectionInterface $connection, int $organizationId): int
{
    setDatabaseContext(['maintenance_override' => 'on', 'lifecycle_reason' => 'Building registered on paper'], $connection);
    $buildingId = (int) $connection->table('buildings')->insertGetId([
        'public_id' => strtolower((string) Str::ulid()),
        'tenant_organization_id' => $organizationId,
        'code' => 'OPS-BLD',
        'name' => 'Operator building',
    ]);
    setDatabaseContext(['maintenance_override' => '', 'lifecycle_reason' => ''], $connection);

    return $buildingId;
}
