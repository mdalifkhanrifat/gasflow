<?php

/**
 * Who reads and writes what a building pays GasFlow (owner decision
 * D73-3/4, design V7.37): the platform writes subscriptions, SaaS invoices
 * and payments and reads them everywhere; the building's owner organization
 * reads its own with subscription.view; a grantee never sees them.
 */

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * A building with a subscription, a SaaS invoice and a payment, its owner
 * organization, and a gas vendor with an active access grant to it.
 *
 * @return array{owner: int, grantee: int, building: int, ids: array<string, int>}
 */
function saasRecordsWorld(): array
{
    $owner = TestRecords::organization(['organization_type' => 'building_owner']);
    $grantee = TestRecords::organization();
    $building = TestRecords::building($owner);
    TestRecords::accessGrant($building, $grantee);
    $subscription = TestRecords::buildingSubscription(['building_id' => $building]);
    $invoice = TestRecords::saasInvoice(['building_subscription_id' => $subscription]);
    $payment = TestRecords::saasPayment(['saas_invoice_id' => $invoice]);

    return [
        'owner' => $owner,
        'grantee' => $grantee,
        'building' => $building,
        'ids' => ['building_subscriptions' => $subscription, 'saas_invoices' => $invoice, 'saas_payments' => $payment],
    ];
}

/**
 * The runtime role acting as a new active member of the organization,
 * holding the given organization role (none when null).
 */
function actAsSaasReader(int $organizationId, ?string $role): void
{
    $userId = TestRecords::user();
    $membershipId = TestRecords::membership($organizationId, $userId);
    if ($role !== null) {
        TestRecords::membershipRole($membershipId, $role);
    }
    useAppRole();
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
}

/**
 * The runtime role acting as the platform super admin, outside any
 * organization.
 */
function actAsSaasKeeper(): void
{
    useAppRole();
    setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => '']);
}

dataset('saas tables', ['building_subscriptions', 'saas_invoices', 'saas_payments']);

describe('SaaS records', function () {
    it('are read by the admin of the building owner', function (string $table) {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasReader($world['owner'], 'organization.admin');

        // Act
        $seen = DB::table($table)->where('id', $world['ids'][$table])->count();

        // Assert
        expect($seen)->toBe(1);
    })->with('saas tables');

    it('are hidden from a member of the owner without subscription.view', function (string $table) {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasReader($world['owner'], null);

        // Act
        $seen = DB::table($table)->where('id', $world['ids'][$table])->count();

        // Assert
        expect($seen)->toBe(0);
    })->with('saas tables');

    it('are hidden from the admin of a grantee of the building', function (string $table) {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasReader($world['grantee'], 'organization.admin');

        // Act
        $seen = DB::table($table)->where('id', $world['ids'][$table])->count();

        // Assert
        expect($seen)->toBe(0);
    })->with('saas tables');

    it('are hidden from the admin of another organization', function (string $table) {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasReader(TestRecords::organization(), 'organization.admin');

        // Act
        $seen = DB::table($table)->where('id', $world['ids'][$table])->count();

        // Assert
        expect($seen)->toBe(0);
    })->with('saas tables');

    it('are read by the platform in every organization without a switch', function (string $table) {
        // Arrange
        $first = saasRecordsWorld();
        $second = saasRecordsWorld();
        actAsSaasKeeper();

        // Act
        $seen = DB::table($table)->whereIn('id', [$first['ids'][$table], $second['ids'][$table]])->count();

        // Assert
        expect($seen)->toBe(2);
    })->with('saas tables');

    it('are read by the platform while switched into another organization', function () {
        // Arrange
        $world = saasRecordsWorld();
        $elsewhere = TestRecords::organization();
        useAppRole();
        setDatabaseContext(['user_id' => fixturePlatformAdminId(), 'organization_id' => $elsewhere]);

        // Act
        $seen = DB::table('building_subscriptions')->where('id', $world['ids']['building_subscriptions'])->count();

        // Assert
        expect($seen)->toBe(1);
    });

    it('are not written by the admin of the building owner', function (Closure $write) {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasReader($world['owner'], 'organization.admin');

        // Act & Assert
        expect(fn () => $write($world))->toThrow(QueryException::class, 'needs permission platform.subscription.manage');
    })->with([
        'subscribe a building' => [fn (array $world) => DB::table('building_subscriptions')->insert([
            'building_id' => $world['building'], 'starts_at' => now(),
            'plan_version_id' => DB::table('building_subscriptions')->where('id', $world['ids']['building_subscriptions'])->value('plan_version_id'),
        ])],
        'extend a subscription' => [fn (array $world) => DB::table('building_subscriptions')
            ->where('id', $world['ids']['building_subscriptions'])->update(['current_period_end' => '2037-01-01'])],
        'issue a SaaS invoice' => [fn (array $world) => DB::table('saas_invoices')->insert([
            'building_subscription_id' => $world['ids']['building_subscriptions'], 'invoice_no' => 'SINV-OWN', 'subtotal' => 1, 'total' => 1, 'issued_at' => now(),
        ])],
        'extend a due date' => [fn (array $world) => DB::table('saas_invoices')
            ->where('id', $world['ids']['saas_invoices'])->update(['due_at' => '2031-01-01'])],
        'record a payment' => [fn (array $world) => DB::table('saas_payments')->insert([
            'saas_invoice_id' => $world['ids']['saas_invoices'], 'amount' => 1500, 'method' => 'bkash',
        ])],
        'settle a payment' => [fn (array $world) => DB::table('saas_payments')
            ->where('id', $world['ids']['saas_payments'])->update(['status' => 'succeeded'])],
    ]);

    it('are written by the platform without a switch', function () {
        // Arrange
        $world = saasRecordsWorld();
        actAsSaasKeeper();

        // Act
        DB::table('saas_invoices')->where('id', $world['ids']['saas_invoices'])->update(['due_at' => '2027-02-01 00:00:00+06']);

        // Assert
        expect(DB::table('saas_invoices')->where('id', $world['ids']['saas_invoices'])->value('due_at'))->toStartWith('2027-01-31');
    });
});
