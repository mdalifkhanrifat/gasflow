<?php

/**
 * The accounts that take online payments (Phase 10D, V7.82): set up by an
 * administrator, in the sandbox, their secrets encrypted and never shown.
 */

use App\Enums\Payments\GatewayProvider;
use App\Models\Payments\PaymentGateway;
use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->url = '/api/v1/tenancy/payment-gateways';
    $this->store = ['identifier' => 'citygas-test', 'active' => true, 'secrets' => ['store_password' => 'sesame-1']];
    $this->organizationId = TestRecords::organization();
    // Signs a member in with the role, in the organization, as the runtime role.
    $this->signIn = function (int $organizationId, string $role = 'organization.admin'): void {
        DB::statement('RESET ROLE');
        $user = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);
        $this->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        useAppRole();
    };
    $this->secrets = fn (string $provider = 'sslcommerz'): array => PaymentGateway::accountOf($this->organizationId, GatewayProvider::from($provider))->credentials_encrypted;
});

describe('the accounts', function () {
    it('start with the providers there are, SSLCommerz first', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $gateways = $this->getJson($this->url)->assertOk()->json('data');

        // Assert
        expect(array_map(fn (array $gateway): array => [$gateway['provider'], $gateway['saved'], $gateway['active']], $gateways))
            ->toBe([['sslcommerz', false, false], ['bkash', false, false]]);
    });

    it('leave out a provider the platform switched off', function () {
        // Arrange
        DB::table('integration_providers')->where('code', 'bkash')->update(['status' => 'inactive']);
        ($this->signIn)($this->organizationId);

        // Act
        $listed = $this->getJson($this->url)->json('data.*.provider');
        $refused = $this->putJson("{$this->url}/bkash", ['identifier' => '01712345678', 'active' => true, 'secrets' => ['app_key' => 'a', 'app_secret' => 'b', 'username' => 'c', 'password' => 'd']]);

        // Assert
        expect($listed)->toBe(['sslcommerz']);
        $refused->assertNotFound();
    });

    it('are only for who may manage them', function (string $role) {
        // Arrange
        ($this->signIn)($this->organizationId, $role);

        // Act
        $read = $this->getJson($this->url);
        $write = $this->putJson("{$this->url}/sslcommerz", $this->store);

        // Assert
        $read->assertForbidden();
        $write->assertForbidden();
    })->with(['organization.vendor_staff']);
});

describe('setting one up', function () {
    it('saves the account without giving its secrets back', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $response = $this->putJson("{$this->url}/sslcommerz", $this->store);

        // Assert
        $response->assertOk()->assertJson(['data' => ['saved' => true, 'active' => true, 'identifier' => 'citygas-test', 'environment' => 'sandbox']]);
        expect($response->content().$this->getJson($this->url)->content())->not->toContain('sesame-1');
    });

    it('keeps the secrets encrypted, and out of the trail', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $this->putJson("{$this->url}/sslcommerz", $this->store)->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        $kept = json_encode([DB::table('organization_payment_gateways')->get(), DB::table('data_change_logs')->where('entity_name', 'organization_payment_gateways')->get()]);
        expect($kept)->not->toContain('sesame-1')
            ->and(($this->secrets)())->toBe(['store_password' => 'sesame-1']);
    });

    it('keeps a secret that is left empty', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $bkash = ['identifier' => '01712345678', 'active' => false];
        $this->putJson("{$this->url}/bkash", $bkash + ['secrets' => ['app_key' => 'a', 'app_secret' => 'b', 'username' => 'c', 'password' => 'd']])->assertOk();

        // Act
        $this->putJson("{$this->url}/bkash", $bkash + ['secrets' => ['app_key' => '', 'app_secret' => 'new', 'username' => '', 'password' => '']])->assertOk();

        // Assert
        expect(($this->secrets)('bkash'))->toEqual(['app_key' => 'a', 'app_secret' => 'new', 'username' => 'c', 'password' => 'd']);
    });

    it('asks for the secrets again when it becomes another account', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $this->putJson("{$this->url}/sslcommerz", $this->store)->assertOk();

        // Act
        $response = $this->putJson("{$this->url}/sslcommerz", ['identifier' => 'another-store', 'active' => true, 'secrets' => ['store_password' => '']]);

        // Assert
        $response->assertJsonValidationErrors('secrets.store_password');
    });

    it('refuses what is not an account', function (array $with, string $field) {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $response = $this->putJson("{$this->url}/sslcommerz", [...$this->store, ...$with]);

        // Assert
        $response->assertJsonValidationErrors($field);
    })->with([
        'no store' => [['identifier' => ''], 'identifier'],
        'no secrets' => [['secrets' => null], 'secrets.store_password'],
        'a secret of another provider' => [['secrets' => ['store_password' => 'x', 'app_key' => 'y']], 'secrets'],
    ]);

    it('knows no other provider', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $response = $this->putJson("{$this->url}/nagad", $this->store);

        // Assert
        $response->assertNotFound();
    });

    it('leaves the accounts of another organization alone', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $this->putJson("{$this->url}/sslcommerz", $this->store)->assertOk();
        DB::statement('RESET ROLE');
        ($this->signIn)(TestRecords::organization());

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertJsonPath('data.0.saved', false)->assertJsonPath('data.0.identifier', null);
    });
});

describe('the database', function () {
    beforeEach(function () {
        // Writes a gateway as the runtime role, as a member with the role.
        $this->write = function (string $role, array $with = [], string $table = 'organization_payment_gateways'): void {
            ($this->signIn)($this->organizationId, $role);
            setDatabaseContext(['user_id' => auth()->id(), 'organization_id' => $this->organizationId]);
            DB::table($table)->insert([
                'organization_id' => $this->organizationId, 'provider' => 'sslcommerz', 'credentials_encrypted' => encrypt('x'), ...$with,
            ]);
        };
    });

    it('takes one of an administrator', function () {
        // Act
        ($this->write)('organization.admin');

        // Assert
        expect(DB::table('organization_payment_gateways')->count())->toBe(1);
    });

    it('refuses one that may not be written', function (string $role, array $with, string $table) {
        // Act & Assert
        expect(fn () => ($this->write)($role, $with, $table))->toThrow(QueryException::class, "row-level security policy for table \"{$table}\"");
    })->with([
        'by staff' => ['organization.vendor_staff', [], 'organization_payment_gateways'],
        'for real money' => ['organization.admin', ['environment' => 'production'], 'organization_payment_gateways'],
        'an SMS account' => ['organization.admin', ['provider' => 'sms_generic'], 'organization_sms_gateways'],
    ]);

    it('refuses a secret in plain text', function () {
        // Act & Assert
        expect(fn () => TestRecords::paymentGateway(['credentials_encrypted' => 'my password']))->toThrow(QueryException::class, 'ck_organization_payment_gateways_encrypted');
    });

    it('keeps the provider of a gateway', function () {
        // Arrange
        $id = TestRecords::paymentGateway();

        // Act & Assert
        expect(fn () => DB::table('organization_payment_gateways')->where('id', $id)->update(['provider' => 'nagad']))->toThrow(QueryException::class, 'provider can no longer change');
    });
});
