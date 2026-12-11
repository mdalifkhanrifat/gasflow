<?php

/**
 * Writing SaaS invoices and payments (platform.subscription.manage, V7.37):
 * issue a numbered invoice to a running subscription, void it or mark it
 * overdue, record payments and decide or refund them, the invoice always
 * moving to the status its balance gives. Refused to everyone else; the
 * database rules stay the second layer, and every write leaves the
 * invoice's status true at COMMIT.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

dataset('saas invoice write layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * A new platform user with the given platform role and the two-factor it may require.
 */
function saasInvoiceWriter(string $role = 'platform.super_admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId($role)]);

    return $user;
}

/**
 * Signs the user in (in the organization's context when given) and, under
 * row-level security, ends the arrange as the runtime role.
 */
function writeSaasInvoicesAs(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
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
 * An invoice of 1,500 on a new running subscription, in the given status.
 */
function openSaasInvoice(string $status = 'issued'): int
{
    return TestRecords::saasInvoice(['building_subscription_id' => TestRecords::buildingSubscription(), 'status' => $status]);
}

/**
 * Runs the checks the database defers to COMMIT (the invoice's status
 * against its payments) now; a mismatch throws.
 */
function checkSaasInvoicesAtCommit(): void
{
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
}

/**
 * @return array<string, mixed> the row as the owner role sees it
 */
function saasRow(string $table, int $id): array
{
    DB::statement('RESET ROLE');

    return (array) DB::table($table)->where('id', $id)->first();
}

describe('issuing an invoice', function () {
    it('numbers it, bills the plan\'s currency and makes it due at the end of the day on the building\'s calendar', function (bool $rowLevelSecurity) {
        // Arrange
        $buildingId = TestRecords::building(null, ['timezone' => 'Asia/Dhaka']);
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => $buildingId]);
        $dueOn = now()->addDays(10)->toDateString();
        writeSaasInvoicesAs(saasInvoiceWriter(), $rowLevelSecurity);

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '1500', 'tax_total' => '225.5', 'due_on' => $dueOn]);

        // Assert
        $response->assertCreated()
            ->assertJsonPath('data.invoice_no', 'SAAS-'.now()->format('Y').'-0001')
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.currency', 'BDT')
            ->assertJsonPath('data.subtotal', '1500.00')
            ->assertJsonPath('data.tax_total', '225.50')
            ->assertJsonPath('data.total', '1725.50')
            ->assertJsonPath('data.due', '1725.50')
            ->assertJsonPath('data.subscription.id', $subscriptionId)
            ->assertJsonPath('data.organization.id', fn (?string $id): bool => $id !== null);
        expect(Carbon::parse($response->json('data.due_at'))->equalTo(Carbon::parse($dueOn.' 23:59:59', 'Asia/Dhaka')))->toBeTrue()
            ->and(Carbon::parse($response->json('data.issued_at'))->equalTo(now()))->toBeTrue();
    })->with('saas invoice write layers');

    it('continues from the year\'s last number and ignores other numbers', function () {
        // Arrange
        $year = now()->format('Y');
        TestRecords::saasInvoice(['building_subscription_id' => TestRecords::buildingSubscription(), 'invoice_no' => "SAAS-{$year}-0041"]);
        TestRecords::saasInvoice(['building_subscription_id' => TestRecords::buildingSubscription(), 'invoice_no' => "SAAS-{$year}-OLD"]);
        TestRecords::saasInvoice(['building_subscription_id' => TestRecords::buildingSubscription(), 'invoice_no' => 'SAAS-2001-0900']);
        $subscriptionId = TestRecords::buildingSubscription();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '100']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.invoice_no', "SAAS-{$year}-0042")->assertJsonPath('data.due_at', null);
    });

    it('refuses an ended subscription', function () {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription(['status' => 'cancelled']);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '100']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['subscription_id' => __('subscriptions.invoice_subscription_ended')]);
    });

    it('refuses an unknown subscription', function () {
        // Arrange
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => 999999999, 'subtotal' => '100']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['subscription_id' => __('subscriptions.invoice_subscription_unknown')]);
    });

    it('refuses a due day in the past and an amount with more than two decimals', function () {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '10.555', 'due_on' => now()->subDays(2)->toDateString()]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['subtotal', 'due_on']);
    });

    it('is refused to an organization admin, even for its own building', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId)]);
        $member = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $member->id), 'organization.admin');
        writeSaasInvoicesAs($member, $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '100']);

        // Assert
        $response->assertForbidden();
    })->with('saas invoice write layers');

    it('is refused to a platform user without platform.subscription.manage', function () {
        // Arrange
        $subscriptionId = TestRecords::buildingSubscription();
        writeSaasInvoicesAs(saasInvoiceWriter('platform.test_role'));

        // Act
        $response = test()->postJson('/api/v1/platform/saas-invoices', ['subscription_id' => $subscriptionId, 'subtotal' => '100']);

        // Assert
        $response->assertForbidden();
    });
});

describe('voiding or marking an invoice overdue', function () {
    it('voids an issued invoice with its reason and fails its pending payments', function (bool $rowLevelSecurity) {
        // Arrange
        $invoiceId = openSaasInvoice();
        $pending = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);
        writeSaasInvoicesAs(saasInvoiceWriter(), $rowLevelSecurity);

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/status", ['status' => 'void', 'reason' => 'Issued twice']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'void')->assertJsonPath('data.payments.0.status', 'failed');
        checkSaasInvoicesAtCommit();
        expect(saasRow('saas_payments', $pending)['status'])->toBe('failed');
    })->with('saas invoice write layers');

    it('needs a reason to void', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/status", ['status' => 'void']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('does not void an invoice something has paid', function (string $status) {
        // Arrange
        $invoiceId = openSaasInvoice($status);
        if ($status === 'overdue') {
            TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'status' => 'succeeded', 'paid_at' => now()]);
        }
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/status", ['status' => 'void', 'reason' => 'Wrong']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('status');
    })->with(['partially paid' => 'partially_paid', 'overdue with a payment' => 'overdue', 'paid' => 'paid']);

    it('marks an owing invoice overdue and keeps it so after a part payment', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $marked = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/status", ['status' => 'overdue']);
        $paid = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '500', 'method' => 'bkash']);

        // Assert
        $marked->assertOk()->assertJsonPath('data.status', 'overdue');
        $paid->assertCreated()->assertJsonPath('data.status', 'overdue')->assertJsonPath('data.due', '1000.00');
        checkSaasInvoicesAtCommit();
    });

    it('does not mark a paid invoice overdue', function () {
        // Arrange
        $invoiceId = openSaasInvoice('paid');
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/status", ['status' => 'overdue']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.invoice_status_not_allowed')]);
    });

    it('is not found for an unknown invoice', function () {
        // Arrange
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson('/api/v1/platform/saas-invoices/999999999/status', ['status' => 'overdue']);

        // Assert
        $response->assertNotFound();
    });
});

describe('recording a payment', function () {
    it('moves the invoice to partially paid, then paid, stamping the payment time', function (bool $rowLevelSecurity) {
        // Arrange
        $invoiceId = openSaasInvoice();
        writeSaasInvoicesAs(saasInvoiceWriter(), $rowLevelSecurity);

        // Act
        $first = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '500', 'method' => 'bkash', 'provider_reference' => 'TRX-1']);
        $second = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1000.00', 'method' => 'bank']);

        // Assert
        $first->assertCreated()->assertJsonPath('data.status', 'partially_paid')->assertJsonPath('data.paid', '500.00')->assertJsonPath('data.due', '1000.00');
        $second->assertCreated()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.due', '0.00')
            ->assertJsonPath('data.payments', fn (array $payments): bool => count($payments) === 2
                && $payments[0]['provider_reference'] === 'TRX-1' && $payments[0]['status'] === 'succeeded'
                && Carbon::parse($payments[0]['paid_at'])->equalTo(now()));
        checkSaasInvoicesAtCommit();
    })->with('saas invoice write layers');

    it('leaves the invoice as it is for a pending payment, then settles it when the payment succeeds', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $pending = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1500', 'method' => 'sslcommerz', 'status' => 'pending']);
        $paymentId = $pending->json('data.payments.0.id');
        $decided = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'succeeded']);

        // Assert
        $pending->assertCreated()->assertJsonPath('data.status', 'issued')->assertJsonPath('data.payments.0.paid_at', null);
        $decided->assertOk()->assertJsonPath('data.status', 'paid')->assertJsonPath('data.payments.0.paid_at', fn (?string $at): bool => $at !== null);
        checkSaasInvoicesAtCommit();
    });

    it('refuses more than the invoice still owes', function () {
        // Arrange
        $invoiceId = openSaasInvoice('partially_paid');
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1000.01', 'method' => 'cash']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => __('subscriptions.payment_above_due', ['due' => '1000.00'])]);
    });

    it('refuses an invoice that takes no payment', function (string $status) {
        // Arrange
        $invoiceId = openSaasInvoice($status);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1', 'method' => 'cash']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['invoice' => __('subscriptions.invoice_not_open')]);
    })->with(['void', 'paid']);

    it('refuses an unknown method and a provider reference already used', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        TestRecords::saasPayment(['provider_reference' => 'TRX-USED']);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1', 'method' => 'cheque', 'provider_reference' => 'TRX-USED']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['method', 'provider_reference']);
    });

    it('is refused to an organization admin', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $subscriptionId = TestRecords::buildingSubscription(['building_id' => TestRecords::building($organizationId)]);
        $invoiceId = TestRecords::saasInvoice(['building_subscription_id' => $subscriptionId]);
        $member = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $member->id), 'organization.admin');
        writeSaasInvoicesAs($member, organizationId: $organizationId);

        // Act
        $response = test()->postJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments", ['amount' => '1', 'method' => 'cash']);

        // Assert
        $response->assertForbidden();
    });
});

describe('deciding or refunding a payment', function () {
    it('leaves the invoice as it is when a pending payment fails', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        $paymentId = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'failed']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'issued')->assertJsonPath('data.payments.0.status', 'failed');
        checkSaasInvoicesAtCommit();
    });

    it('reopens a paid invoice when its payment is refunded, with the reason', function (bool $rowLevelSecurity) {
        // Arrange
        $invoiceId = openSaasInvoice('paid');
        $paymentId = (int) DB::table('saas_payments')->where('saas_invoice_id', $invoiceId)->value('id');
        writeSaasInvoicesAs(saasInvoiceWriter(), $rowLevelSecurity);

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'refunded', 'reason' => 'Paid twice by the bank']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'issued')->assertJsonPath('data.due', '1500.00')->assertJsonPath('data.payments.0.status', 'refunded');
        checkSaasInvoicesAtCommit();
    })->with('saas invoice write layers');

    it('needs a reason to refund', function () {
        // Arrange
        $invoiceId = openSaasInvoice('paid');
        $paymentId = (int) DB::table('saas_payments')->where('saas_invoice_id', $invoiceId)->value('id');
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'refunded']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('reason');
    });

    it('refuses a move the payment\'s status does not allow', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        $paymentId = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId]);
        DB::table('saas_payments')->where('id', $paymentId)->update(['status' => 'failed']);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'succeeded']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.payment_status_not_allowed')]);
    });

    it('refuses a pending payment that would pay beyond the total', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        $paymentId = TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => '1000']);
        TestRecords::saasPayment(['saas_invoice_id' => $invoiceId, 'amount' => '1000', 'status' => 'succeeded', 'paid_at' => now()]);
        DB::table('saas_invoices')->where('id', $invoiceId)->update(['status' => 'partially_paid']);
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$paymentId}/status", ['status' => 'succeeded']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => __('subscriptions.payment_above_due', ['due' => '500.00'])]);
    });

    it('is not found for a payment of another invoice', function () {
        // Arrange
        $invoiceId = openSaasInvoice();
        $otherPayment = TestRecords::saasPayment();
        writeSaasInvoicesAs(saasInvoiceWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/saas-invoices/{$invoiceId}/payments/{$otherPayment}/status", ['status' => 'failed']);

        // Assert
        $response->assertNotFound();
    });
});

describe('the payment methods', function () {
    it('lists the usable methods with their names in every language', function () {
        // Arrange
        DB::table('payment_method_catalog')->where('code', 'other')->update(['is_active' => false]);
        writeSaasInvoicesAs(User::factory()->create());

        // Act
        $response = test()->getJson('/api/v1/payment-methods');

        // Assert
        $response->assertOk()
            ->assertJsonMissing(['code' => 'other'])
            ->assertJsonFragment(['code' => 'bkash', 'name' => ['bn' => 'বিকাশ', 'en' => 'bKash'], 'type' => 'wallet']);
    });
});
