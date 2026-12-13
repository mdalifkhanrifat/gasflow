<?php

/**
 * The history of one record through the API (D78-3): what changed (old →
 * new), who, when and why, for whoever may read the record; device and place
 * only with audit.view. The trails stay under their row-level security (D60);
 * what the platform changed in an organization's own invoice or subscription
 * is told to that organization without the person, device or place (D79).
 */

use App\Http\Resources\Lifecycle\HistoryEntryResource;
use App\Models\User;
use App\Services\Lifecycle\History\RecordHistory;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId);
});

function historySuperAdmin(): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => 'Sadia Super']);
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $user;
}

function historyMember(int $organizationId, string $role = 'organization.admin'): User
{
    $user = User::factory()->withTwoFactor()->create(['name' => 'Amina Admin']);
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);

    return $user;
}

/**
 * An invoice on a new subscription of the building.
 */
function historyInvoice(int $buildingId): int
{
    return TestRecords::saasInvoice(['building_subscription_id' => TestRecords::buildingSubscription(['building_id' => $buildingId])]);
}

/**
 * Voids the invoice as the given user, with a reason, from a phone in Dhaka.
 */
function voidInvoiceAs(int $invoiceId, User $by, ?int $organizationId = null): void
{
    $context = ['user_id' => $by->id, 'organization_id' => $organizationId ?? '', 'lifecycle_reason' => 'Wrong amount', 'device_kind' => 'mobile', 'ip_city' => 'Dhaka'];
    setDatabaseContext($context);
    DB::table('saas_invoices')->where('id', $invoiceId)->update(['status' => 'void']);
    setDatabaseContext(array_fill_keys(array_keys($context), ''));
}

function readHistoryAs(User $user, ?int $organizationId = null): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    useAppRole();
}

describe('the changes of a record', function () {
    it('shows what changed, who did it and why', function () {
        // Arrange
        $admin = historySuperAdmin();
        $invoiceId = historyInvoice($this->buildingId);
        voidInvoiceAs($invoiceId, $admin);
        readHistoryAs($admin);

        // Act
        $entry = last(test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data'));

        // Assert
        expect($entry)->toMatchArray(['operation' => 'update', 'changed_by' => 'Sadia Super', 'actor' => 'user', 'reason' => 'Wrong amount'])
            ->and($entry['changes'])->toContain(['column' => 'status', 'old' => 'issued', 'new' => 'void']);
    });

    it('starts with the creation, without the first values', function () {
        // Arrange
        $invoiceId = historyInvoice($this->buildingId);
        readHistoryAs(historySuperAdmin());

        // Act
        $entry = test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data.0');

        // Assert
        expect($entry)->toMatchArray(['operation' => 'insert', 'changes' => [], 'changed_by' => null, 'actor' => 'system']);
    });

    it('lists a status change once, although both trails hold it', function () {
        // Arrange
        $admin = historySuperAdmin();
        $invoiceId = historyInvoice($this->buildingId);
        voidInvoiceAs($invoiceId, $admin);
        readHistoryAs($admin);

        // Act
        $entries = test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data');

        // Assert
        expect(array_column($entries, 'operation'))->toBe(['insert', 'update']);
    });

    it('comes in pages', function () {
        // Arrange
        $versionId = TestRecords::planVersion();
        foreach (range(1, 10) as $days) {
            DB::table('plan_versions')->where('id', $versionId)->update(['trial_days' => $days]);
        }
        readHistoryAs(historySuperAdmin());

        // Act
        $response = test()->getJson("/api/v1/history/plan-version/{$versionId}?per_page=10&page=2");

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 11)
            ->assertJsonPath('data.0.changes', [['column' => 'trial_days', 'old' => 9, 'new' => 10]]);
    });
});

describe('the trails', function () {
    it('are read from the status trail when the table has no data trail', function () {
        // Arrange
        $sessionId = TestRecords::accessSession();
        DB::table('access_sessions')->where('id', $sessionId)->update(['status' => 'revoked', 'ended_at' => now(), 'end_reason' => 'revoked']);

        // Act
        $entries = app(RecordHistory::class)->of('access_sessions', (string) $sessionId)->items();

        // Assert
        expect($entries)->toHaveCount(1)
            ->and($entries[0]->operation)->toBe('update')
            ->and($entries[0]->changes)->toEqualCanonicalizing([
                ['column' => 'status', 'old' => 'active', 'new' => 'revoked'],
                ['column' => 'is_active', 'old' => true, 'new' => false],
            ]);
    });

    it('say that a secret changed, never its value', function () {
        // Arrange
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update(['remember_token' => 'fresh-token']);

        // Act
        $entry = last(app(RecordHistory::class)->of('users', (string) $user->id)->items());

        // Assert
        expect($entry->changes)->toBe([['column' => 'remember_token', 'old' => '[redacted]', 'new' => '[redacted]']]);
    });
});

describe('who reads it', function () {
    it('shows the device and place with audit.view', function () {
        // Arrange
        $admin = historySuperAdmin();
        $invoiceId = historyInvoice($this->buildingId);
        voidInvoiceAs($invoiceId, $admin);
        readHistoryAs($admin);

        // Act
        $entry = last(test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data'));

        // Assert
        expect($entry)->toMatchArray(['device_kind' => 'mobile', 'ip_city' => 'Dhaka']);
    });

    it('leaves the device and place out without audit.view', function () {
        // Arrange
        $entry = app(RecordHistory::class)->of('saas_invoices', (string) historyInvoice($this->buildingId))->items()[0];

        // Act
        $row = (new HistoryEntryResource($entry))->toArray(Request::create('/api/v1/history/saas-invoice/1'));

        // Assert
        expect($row)->toHaveKey('reason')->not->toHaveKeys(['device_kind', 'ip_city', 'geo']);
    });

    it('tells an organization admin what the platform changed, not who, from where or on what', function () {
        // Arrange
        $invoiceId = historyInvoice($this->buildingId);
        voidInvoiceAs($invoiceId, historySuperAdmin());
        readHistoryAs(historyMember($this->organizationId), $this->organizationId);

        // Act
        $entries = test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data');

        // Assert
        expect(array_column($entries, 'operation'))->toBe(['insert', 'update'])
            ->and($entries[1])->toMatchArray(['actor' => 'platform', 'changed_by' => null, 'reason' => 'Wrong amount', 'device_kind' => null, 'ip_city' => null])
            ->and($entries[1]['changes'])->toContain(['column' => 'status', 'old' => 'issued', 'new' => 'void']);
    });

    it('lists an entry the organization reads in its own trail once', function () {
        // Arrange
        $admin = historyMember($this->organizationId);
        $invoiceId = historyInvoice($this->buildingId);
        voidInvoiceAs($invoiceId, $admin, $this->organizationId);
        readHistoryAs($admin, $this->organizationId);

        // Act
        $entries = test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}")->assertOk()->json('data');

        // Assert
        expect(array_column($entries, 'actor'))->toBe(['system', 'user']);
    });

    it('answers 404 to someone who may not read the record', function (string $type) {
        // Arrange
        $invoiceId = historyInvoice($this->buildingId);
        $ids = [
            'saas-invoice' => $invoiceId,
            'subscription' => (int) DB::table('saas_invoices')->where('id', $invoiceId)->value('building_subscription_id'),
            'plan-version' => TestRecords::activePlanVersion(),
        ];
        readHistoryAs(historyMember($this->organizationId, 'organization.vendor_staff'), $this->organizationId);

        // Act
        $response = test()->getJson("/api/v1/history/{$type}/{$ids[$type]}");

        // Assert
        $response->assertNotFound();
    })->with(['saas-invoice', 'subscription', 'plan-version']);

    it('answers 404 for a grantee of the building', function () {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId);
        $invoiceId = historyInvoice($this->buildingId);
        readHistoryAs(historyMember($granteeId), $granteeId);

        // Act
        $response = test()->getJson("/api/v1/history/saas-invoice/{$invoiceId}");

        // Assert
        $response->assertNotFound();
    });

    it('answers 404 for an unknown type or record', function (string $path) {
        // Arrange
        readHistoryAs(historySuperAdmin());

        // Act
        $response = test()->getJson("/api/v1/history/{$path}");

        // Assert
        $response->assertNotFound();
    })->with(['unknown type' => ['user/1'], 'unknown record' => ['saas-invoice/999999999']]);
});
