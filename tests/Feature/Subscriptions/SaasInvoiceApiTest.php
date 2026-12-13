<?php

/**
 * Reading SaaS invoices (design V7.37/V7.41): the platform lists every one
 * with its balance, building and owner, without an organization context; an
 * organization's holder of subscription.view lists those of the buildings it
 * owns; a grantee and everyone else see none. Under row-level security and
 * by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

dataset('saas invoice layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

/**
 * A new platform user with the given platform role and the two-factor it may require.
 */
function saasInvoicePlatformUser(string $role = 'platform.super_admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId($role)]);

    return $user;
}

/**
 * A new active member of the organization with the given organization role.
 */
function saasInvoiceMember(int $organizationId, string $role = 'organization.admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);

    return $user;
}

/**
 * Signs the user in (in the organization's context when given) and, under
 * row-level security, ends the arrange as the runtime role.
 */
function readSaasInvoicesAs(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * An invoice on a new subscription of the given building (a new building when none is given).
 *
 * @param  array<string, mixed>  $overrides
 */
function saasInvoiceOf(?int $buildingId = null, array $overrides = []): int
{
    $subscriptionId = TestRecords::buildingSubscription(['building_id' => $buildingId ?? TestRecords::building()]);

    return TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId, ...$overrides]);
}

/**
 * @return list<string> the invoice numbers of the listed invoices, in order
 */
function listedSaasInvoices(string $url): array
{
    return array_column(test()->getJson($url)->assertOk()->json('data'), 'invoice_no');
}

describe('the platform listing', function () {
    it('shows an invoice of an organization the platform does not belong to, with its balance, building, owner and plan', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization(['code' => 'PADMA', 'name' => 'Padma Gas']);
        $buildingId = TestRecords::building($organizationId, ['code' => 'LAKE-1', 'name' => 'Lake View']);
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 14]);
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => $versionId]);
        $invoiceId = TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId, 'invoice_no' => 'SAAS-0081',
            'subtotal' => '1500.00', 'tax_total' => '0.00', 'total' => '1500.00', 'status' => 'partially_paid']);
        $building = ['id' => (string) DB::table('buildings')->where('id', $buildingId)->value('public_id'), 'code' => 'LAKE-1', 'name' => 'Lake View', 'is_deleted' => false];
        $owner = ['id' => (string) DB::table('organizations')->where('id', $organizationId)->value('public_id'), 'code' => 'PADMA', 'name' => 'Padma Gas'];
        readSaasInvoicesAs(saasInvoicePlatformUser(), $rowLevelSecurity);

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0', fn (array $row): bool => $row['id'] === $invoiceId
            && $row['invoice_no'] === 'SAAS-0081' && $row['status'] === 'partially_paid' && $row['currency'] === 'BDT'
            && $row['total'] === '1500.00' && $row['paid'] === '500.00' && $row['due'] === '1000.00'
            && $row['subscription'] === ['id' => $subscriptionId, 'status' => 'trial']
            && $row['building'] === $building && $row['organization'] === $owner
            && $row['version']['id'] === $versionId && ! array_key_exists('payments', $row));
    })->with('saas invoice layers');

    it('lists the newest issued first', function () {
        // Arrange
        saasInvoiceOf(overrides: ['invoice_no' => 'OLD', 'issued_at' => now()->subMonth()]);
        saasInvoiceOf(overrides: ['invoice_no' => 'NEW', 'issued_at' => now()]);
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $numbers = listedSaasInvoices('/api/v1/platform/saas-invoices');

        // Assert
        expect($numbers)->toBe(['NEW', 'OLD']);
    });

    it('counts the whole platform\'s invoices per status and what the open ones owe beside the page', function () {
        // Arrange
        saasInvoiceOf(overrides: ['status' => 'issued']);
        saasInvoiceOf(overrides: ['status' => 'partially_paid']);
        saasInvoiceOf(overrides: ['status' => 'overdue']);
        saasInvoiceOf(overrides: ['status' => 'paid']);
        saasInvoiceOf(overrides: ['status' => 'void']);
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices?filter[status]=paid');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('summary.statuses', ['issued' => 1, 'overdue' => 1, 'paid' => 1, 'partially_paid' => 1, 'void' => 1])
            ->assertJsonPath('summary.outstanding', ['BDT' => '4000.00']);
    });

    it('shows that a void invoice owes nothing and sorts it so', function () {
        // Arrange
        saasInvoiceOf(overrides: ['invoice_no' => 'OWING', 'subtotal' => '100.00', 'tax_total' => '0.00', 'total' => '100.00', 'status' => 'issued']);
        saasInvoiceOf(overrides: ['invoice_no' => 'VOIDED', 'subtotal' => '900.00', 'tax_total' => '0.00', 'total' => '900.00', 'status' => 'void']);
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices?sort=due');

        // Assert
        expect(array_column($response->assertOk()->json('data'), 'due', 'invoice_no'))->toBe(['VOIDED' => '0.00', 'OWING' => '100.00']);
    });

    it('finds an invoice by its number and by its owner\'s name', function () {
        // Arrange
        $owner = TestRecords::organization(['name' => 'Meghna Housing']);
        saasInvoiceOf(TestRecords::building($owner), ['invoice_no' => 'SAAS-MEGHNA']);
        saasInvoiceOf(overrides: ['invoice_no' => 'SAAS-0042']);
        saasInvoiceOf(overrides: ['invoice_no' => 'SAAS-OTHER']);
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $byOwner = listedSaasInvoices('/api/v1/platform/saas-invoices?search=meghna');
        $byNumber = listedSaasInvoices('/api/v1/platform/saas-invoices?search=0042');

        // Assert
        expect($byOwner)->toBe(['SAAS-MEGHNA'])->and($byNumber)->toBe(['SAAS-0042']);
    });

    it('filters by organization and by subscription', function () {
        // Arrange
        $owner = TestRecords::organization();
        saasInvoiceOf(TestRecords::building($owner), ['invoice_no' => 'OWNED']);
        $subscriptionId = TestRecords::buildingSubscription();
        TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId, 'invoice_no' => 'ON-SUBSCRIPTION']);
        saasInvoiceOf(overrides: ['invoice_no' => 'ELSEWHERE']);
        $ownerId = (string) DB::table('organizations')->where('id', $owner)->value('public_id');
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $byOrganization = listedSaasInvoices('/api/v1/platform/saas-invoices?filter[organization]='.$ownerId);
        $bySubscription = listedSaasInvoices('/api/v1/platform/saas-invoices?filter[subscription]='.$subscriptionId);

        // Assert
        expect($byOrganization)->toBe(['OWNED'])->and($bySubscription)->toBe(['ON-SUBSCRIPTION']);
    });

    it('refuses a subscription filter that is not a list of ids', function () {
        // Arrange
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices?filter[subscription]=abc');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('filter.subscription');
    });

    it('is refused to an organization admin, even for its own buildings', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        saasInvoiceOf(TestRecords::building($organizationId));
        readSaasInvoicesAs(saasInvoiceMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices');

        // Assert
        $response->assertForbidden();
    })->with('saas invoice layers');

    it('is refused to a platform user without platform.subscription.view', function () {
        // Arrange
        saasInvoiceOf();
        readSaasInvoicesAs(saasInvoicePlatformUser('platform.test_role'));

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices');

        // Assert
        $response->assertForbidden();
    });
});

describe('one invoice for the platform', function () {
    it('gives its payments, oldest first, whatever their status', function (bool $rowLevelSecurity) {
        // Arrange
        $invoiceId = saasInvoiceOf(overrides: ['status' => 'partially_paid']);
        $failed = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => '200.00', 'method' => 'nagad']);
        DB::table('saas_payments')->where('id', $failed)->update(['status' => 'failed']);
        readSaasInvoicesAs(saasInvoicePlatformUser(), $rowLevelSecurity);

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices/'.$invoiceId);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.due', '1000.00')
            ->assertJsonPath('data.payments.*.status', ['succeeded', 'failed'])
            ->assertJsonPath('data.payments.1', fn (array $payment): bool => $payment['id'] === $failed
                && $payment['amount'] === '200.00' && $payment['method'] === 'nagad' && $payment['paid_at'] === null);
    })->with('saas invoice layers');

    it('is not found when there is no such invoice', function () {
        // Arrange
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices/999999999');

        // Assert
        $response->assertNotFound();
    });

    it('is refused to an organization admin', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $invoiceId = saasInvoiceOf(TestRecords::building($organizationId));
        readSaasInvoicesAs(saasInvoiceMember($organizationId), organizationId: $organizationId);

        // Act
        $response = test()->getJson('/api/v1/platform/saas-invoices/'.$invoiceId);

        // Assert
        $response->assertForbidden();
    });
});

describe('the owner listing', function () {
    it('shows the invoices of the buildings it owns, not another\'s or a granted one, without an owner', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        saasInvoiceOf(TestRecords::building($organizationId), ['invoice_no' => 'OWN']);
        $granted = TestRecords::building();
        TestRecords::accessGrant($granted, $organizationId);
        saasInvoiceOf($granted, ['invoice_no' => 'GRANTED']);
        saasInvoiceOf(overrides: ['invoice_no' => 'ELSEWHERE']);
        readSaasInvoicesAs(saasInvoiceMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/saas-invoices');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.invoice_no', 'OWN')
            ->assertJsonMissingPath('data.0.organization');
    })->with('saas invoice layers');

    it('sums only its own open invoices beside the page', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        saasInvoiceOf(TestRecords::building($organizationId), ['status' => 'overdue']);
        saasInvoiceOf(overrides: ['status' => 'issued']);
        readSaasInvoicesAs(saasInvoiceMember($organizationId), organizationId: $organizationId);

        // Act
        $response = test()->getJson('/api/v1/saas-invoices');

        // Assert
        $response->assertOk()
            ->assertJsonPath('summary.statuses', ['overdue' => 1])
            ->assertJsonPath('summary.outstanding', ['BDT' => '1500.00']);
    });

    it('refuses the organization filter of the platform', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        readSaasInvoicesAs(saasInvoiceMember($organizationId), organizationId: $organizationId);

        // Act
        $response = test()->getJson('/api/v1/saas-invoices?filter[organization]=x');

        // Assert
        $response->assertUnprocessable();
    });

    it('is refused to the platform without an organization context', function () {
        // Arrange
        saasInvoiceOf();
        readSaasInvoicesAs(saasInvoicePlatformUser());

        // Act
        $response = test()->getJson('/api/v1/saas-invoices');

        // Assert
        $response->assertForbidden();
    });

    it('is refused to a member without subscription.view', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        saasInvoiceOf(TestRecords::building($organizationId));
        readSaasInvoicesAs(saasInvoiceMember($organizationId, 'organization.vendor_staff'), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/saas-invoices');

        // Assert
        $response->assertForbidden();
    })->with('saas invoice layers');
});

describe('one invoice for the owner', function () {
    it('gives an invoice of an own building with its payments', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $invoiceId = saasInvoiceOf(TestRecords::building($organizationId), ['status' => 'paid']);
        readSaasInvoicesAs(saasInvoiceMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->getJson('/api/v1/saas-invoices/'.$invoiceId);

        // Assert
        $response->assertOk()->assertJsonPath('data.due', '0.00')->assertJsonCount(1, 'data.payments');
    })->with('saas invoice layers');

    it('answers an invoice of another organization or a granted building as an unknown one', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $granted = TestRecords::building();
        TestRecords::accessGrant($granted, $organizationId);
        $foreign = [saasInvoiceOf(), saasInvoiceOf($granted)];
        readSaasInvoicesAs(saasInvoiceMember($organizationId), $rowLevelSecurity, $organizationId);

        // Act
        $answers = array_map(fn (int $id) => test()->getJson('/api/v1/saas-invoices/'.$id), [...$foreign, 999999999]);

        // Assert
        expect(array_map(fn ($answer) => [$answer->status(), $answer->json()], $answers))
            ->each->toBe([404, $answers[2]->json()]);
    })->with('saas invoice layers');
});
