<?php

/**
 * The link that opens one bill without signing in (Phase 10A, V7.78). The
 * February bill is 3000 BDT: 100 m3 at 30.
 */

use App\Http\Controllers\Portal\GuestInvoiceController;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->inWorld = function (array $features): void {
        $this->world = new BillingWorld($features);
        $this->world->startBilling();
        $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 2), ['billing_mode' => 'authorized_meter_billing']);
        $this->invoiceId = TestRecords::issuedInvoice($cycleId, [
            'billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId, 'invoice_no' => 'V/B/202602/000'.(1 + DB::table('invoices')->count()),
        ]);
        $this->invoice = "{$this->world->url}/invoices/".DB::table('invoices')->where('id', $this->invoiceId)->value('public_id');
    };
    ($this->inWorld)(['module.billing', 'portal.guest_magic_link']);
    $this->signIn = fn (string $role = 'building.manager', bool $rowLevelSecurity = true) => $this->world->signIn($role, $this->world->vendorId, $rowLevelSecurity);
    $this->make = fn (): string => explode('#', $this->postJson("{$this->invoice}/link")->assertCreated()->json('meta.url'))[1];
    // A visitor: nobody is signed in and the database knows no organization.
    $this->visit = function (string $token): TestResponse {
        nextRequest();
        Auth::guard('web')->logout();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();

        return $this->getJson('/api/v1/guest/invoice', [GuestInvoiceController::TOKEN_HEADER => $token]);
    };
    $this->link = fn (): ?object => DB::table('guest_access_links')->where('invoice_id', $this->invoiceId)->orderByDesc('id')->first();
});

dataset('link layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('making a link', function () {
    it('is for who bills it, and lasts 30 days', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        ($this->signIn)($role, $rowLevelSecurity);

        // Act
        $response = $this->postJson("{$this->invoice}/link");

        // Assert
        $response->assertCreated()->assertJsonPath('data.opened_days', 0);
        expect($response->json('meta.url'))->toMatch('~/bill#[A-Za-z0-9]{43}$~')
            ->and(now()->diffInDays($response->json('data.expires_at')))->toEqualWithDelta(30, 0.01);
    })->with(['building.manager', 'organization.admin'])->with('link layers');

    it('keeps only the hash of the token', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $token = ($this->make)();

        // Assert
        expect(($this->link)()->token_hash)->toBe(hash('sha256', $token));
    });

    it('ends the link before it', function () {
        // Arrange
        ($this->signIn)();
        $first = ($this->make)();
        ($this->make)();

        // Act
        $response = ($this->visit)($first);

        // Assert
        $response->assertNotFound();
    });

    it('is refused to others', function (string $role, string $organization) {
        // Arrange
        $this->world->signIn($role, $this->world->{$organization});

        // Act
        $response = $this->postJson("{$this->invoice}/link");

        // Assert
        $response->assertNotFound();
    })->with([
        'a caretaker of the vendor' => ['building.caretaker', 'vendorId'],
        'the owner of the building' => ['organization.admin', 'ownerId'],
    ]);

    it('needs a plan with guest links', function () {
        // Arrange
        ($this->inWorld)(['module.billing']);
        ($this->signIn)();

        // Act
        $response = $this->postJson("{$this->invoice}/link");

        // Assert
        $response->assertNotFound();
    });

    it('needs an issued bill', function () {
        // Arrange
        $cycleId = TestRecords::billingCycle(TestRecords::approvedReadingPeriod($this->world->buildingId, 3), ['billing_mode' => 'authorized_meter_billing']);
        $draft = TestRecords::invoice($cycleId, ['billing_mode' => 'authorized_meter_billing', 'gas_vendor_organization_id' => $this->world->vendorId]);
        $path = "{$this->world->url}/invoices/".DB::table('invoices')->where('id', $draft)->value('public_id').'/link';
        ($this->signIn)();

        // Act
        $response = $this->postJson($path);

        // Assert
        $response->assertJsonValidationErrors(['link' => __('billing.link_not_issued')]);
    });
});

describe('the link of a bill', function () {
    it('is offered on a plan with guest links', function (array $features, bool $offered) {
        // Arrange
        ($this->inWorld)($features);
        ($this->signIn)();

        // Act
        $response = $this->getJson($this->invoice);

        // Assert
        $response->assertOk()->assertJsonPath('meta.links', $offered);
    })->with([
        'with' => [['module.billing', 'payments.online_gateway', 'portal.guest_magic_link'], true],
        'without' => [['module.billing'], false],
    ]);

    it('is shown without its address', function () {
        // Arrange
        ($this->signIn)();
        ($this->make)();

        // Act
        $response = $this->getJson("{$this->invoice}/link");

        // Assert
        $response->assertOk()->assertJsonPath('data.opened_at', null)->assertJsonMissingPath('meta.url');
    });

    it('is nothing before one is made', function () {
        // Arrange
        ($this->signIn)();

        // Act
        $response = $this->getJson("{$this->invoice}/link");

        // Assert
        $response->assertOk()->assertExactJson(['data' => null]);
    });

    it('opens nothing once revoked', function () {
        // Arrange
        ($this->signIn)();
        $token = ($this->make)();
        $this->deleteJson("{$this->invoice}/link")->assertNoContent();

        // Act
        $response = ($this->visit)($token);

        // Assert
        $response->assertNotFound();
    });
});

describe('a visitor', function () {
    it('sees the one bill and what is still due', function () {
        // Arrange
        ($this->signIn)();
        $token = ($this->make)();
        $customerId = DB::table('invoices')->where('id', $this->invoiceId)->value('customer_id');
        $this->postJson("{$this->world->url}/payments", ['customer_id' => $customerId, 'amount' => 1000, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString()])->assertCreated();

        // Act
        $response = ($this->visit)($token);

        // Assert
        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJson(['data' => [
            'invoice_no' => 'V/B/202602/0001', 'total' => '3000.00', 'paid' => '1000.00', 'due' => '2000.00',
        ]]);
    });

    it('sees no id, phone or address', function () {
        // Arrange
        ($this->signIn)();
        $token = ($this->make)();

        // Act
        $response = ($this->visit)($token);

        // Assert
        expect(array_keys($response->json('data')))->toBe([
            'invoice_no', 'starts_on', 'ends_on', 'vendor', 'customer', 'flat', 'meter_number', 'unit', 'previous_reading', 'current_reading', 'consumption',
            'currency', 'total', 'credited', 'paid', 'due', 'status', 'issued_at', 'due_at', 'lines',
        ]);
    });

    it('is in no organization afterwards', function () {
        // Arrange
        ($this->signIn)();
        $token = ($this->make)();
        ($this->visit)($token)->assertOk();

        // Act
        $seen = DB::table('invoices')->count();

        // Assert
        expect($seen)->toBe(0);
    });

    it('finds nothing with a wrong or missing token', function (string $token) {
        // Arrange
        ($this->signIn)();
        ($this->make)();

        // Act
        $response = ($this->visit)($token);

        // Assert
        $response->assertNotFound();
    })->with(['wrong' => 'nothing', 'missing' => '']);

    it('finds nothing after 30 days', function () {
        // Arrange
        $token = 'an old one';
        TestRecords::guestLink($this->invoiceId, ['token_hash' => hash('sha256', $token), 'created_at' => now()->subDays(31), 'expires_at' => now()->subDays(1)]);

        // Act
        $response = ($this->visit)($token);

        // Assert
        $response->assertNotFound();
    });

    it('is counted once a day', function () {
        // Arrange
        ($this->signIn)();
        $token = ($this->make)();
        ($this->visit)($token)->assertOk();
        ($this->visit)($token)->assertOk();

        // Act
        ($this->signIn)();
        $response = $this->getJson("{$this->invoice}/link");

        // Assert
        $response->assertJsonPath('data.opened_days', 1);
        expect($response->json('data.opened_at'))->not->toBeNull();
    });
});

describe('the database', function () {
    it('refuses a link written past the application', function (?string $role, string $organization, string $message) {
        // Arrange
        $this->world->writeAs($role, $this->world->{$organization});

        // Act & Assert
        expect(fn () => DB::transaction(fn () => TestRecords::guestLink($this->invoiceId)))->toThrow(QueryException::class, $message);
    })->with([
        'without the permission' => ['building.caretaker', 'vendorId', 'needs permission billing.manage'],
        'by the owner of the building' => ['organization.admin', 'ownerId', 'row-level security'],
    ]);

    it('refuses a link on a plan without the feature', function () {
        // Arrange
        ($this->inWorld)(['module.billing']);
        $this->world->writeAs('building.manager', $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::transaction(fn () => TestRecords::guestLink($this->invoiceId)))->toThrow(QueryException::class, 'portal.guest_magic_link');
    });

    it('refuses to revoke one without the permission', function () {
        // Arrange
        $id = TestRecords::guestLink($this->invoiceId);
        $this->world->writeAs('building.caretaker', $this->world->vendorId);

        // Act & Assert
        expect(fn () => DB::transaction(fn () => DB::table('guest_access_links')->where('id', $id)->update(['status' => 'revoked', 'revoked_at' => now()])))
            ->toThrow(QueryException::class, 'needs permission billing.manage');
    });

    it('refuses more than 30 days or a second active link', function (array $second, string $constraint) {
        // Arrange
        $id = TestRecords::guestLink($this->invoiceId);
        $invoiceId = $second === [] ? $this->invoiceId : TestRecords::issuedInvoice();

        // Act & Assert
        expect(fn () => DB::transaction(fn () => TestRecords::guestLink($invoiceId, $second)))->toThrow(QueryException::class, $constraint);
    })->with([
        'longer' => [['expires_at' => now()->addDays(31)], 'ck_guest_access_links_longest'],
        'second' => [[], 'uq_guest_access_links_active'],
    ]);
});
