<?php

/**
 * The Settings API (D73-7, D78-4): the defaults of the request's
 * organization, changed with organization.update only, and the security
 * rules, shown to whoever may see the organization.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

/**
 * Signs a member in with the role, in the organization, as the runtime role.
 */
function signInForSettings(int $organizationId, string $role): void
{
    $user = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    useAppRole();
}

/**
 * @return array{0: string, 1: string}
 */
function storedSettings(int $organizationId): array
{
    DB::statement('RESET ROLE');
    $row = DB::table('organizations')->where('id', $organizationId)->first(['default_locale', 'location_tracking_policy']);

    return [$row->default_locale, $row->location_tracking_policy];
}

describe('reading the settings', function () {
    it('shows a member the defaults of their organization', function () {
        // Arrange
        $organizationId = TestRecords::organization(['name' => 'Padma Gas', 'location_tracking_policy' => 'required']);
        signInForSettings($organizationId, 'organization.vendor_staff');

        // Act
        $response = $this->getJson('/api/v1/tenancy/settings');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.organization.name', 'Padma Gas')
            ->assertJsonPath('data.organization.default_locale', 'bn')
            ->assertJsonPath('data.organization.location_tracking_policy', 'required');
    });

    it('shows the security rules in force', function () {
        // Arrange
        config(['identity.idle_session_minutes' => 45]);
        signInForSettings(TestRecords::organization(), 'organization.admin');

        // Act
        $security = $this->getJson('/api/v1/tenancy/settings')->json('data.security');

        // Assert
        expect($security)->toBe([
            'idle_session_minutes' => 45,
            'mfa_roles' => ['organization.admin', 'platform.super_admin'],
        ]);
    });

    it('shows platform staff outside an organization only the rules', function () {
        // Arrange
        $super = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $super->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        $this->actingAs($super);
        useAppRole();

        // Act
        $response = $this->getJson('/api/v1/tenancy/settings');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.organization', null)
            ->assertJsonStructure(['data' => ['security' => ['idle_session_minutes', 'mfa_roles']]]);
    });

    it('is refused without organization.view', function () {
        // Arrange
        $this->actingAs(User::factory()->create());
        useAppRole();

        // Act
        $response = $this->getJson('/api/v1/tenancy/settings');

        // Assert
        $response->assertForbidden();
    });
});

describe('changing the defaults', function () {
    beforeEach(function () {
        $this->organizationId = TestRecords::organization();
        $this->settings = ['default_locale' => 'en', 'location_tracking_policy' => 'off'];
    });

    it('is done by an admin of the organization', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.admin');

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', $this->settings);

        // Assert
        $response->assertOk()->assertJsonPath('data.organization.location_tracking_policy', 'off');
        expect(storedSettings($this->organizationId))->toBe(['en', 'off']);
    });

    it('chooses what customers are told', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.admin');

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', $this->settings + ['customer_messages' => ['invoice.issued:email']]);

        // Assert
        $response->assertOk()->assertJsonPath('data.organization.customer_messages', ['invoice.issued:email']);
    });

    it('refuses a message it does not know', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.admin');

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', $this->settings + ['customer_messages' => ['invoice.issued:letter']]);

        // Assert
        $response->assertJsonValidationErrors('customer_messages.0');
    });

    it('leaves the profile as it is', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.admin');

        // Act
        $this->putJson('/api/v1/tenancy/settings', $this->settings + ['name' => 'Taken over'])->assertOk();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('organizations')->where('id', $this->organizationId)->value('name'))->not->toBe('Taken over');
    });

    it('is refused to a member without organization.update', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.vendor_staff');

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', $this->settings);

        // Assert
        $response->assertForbidden();
        expect(storedSettings($this->organizationId))->toBe(['bn', 'optional']);
    });

    it('is refused to platform staff switched into the organization', function () {
        // Arrange
        $super = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $super->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);
        $publicId = (string) DB::table('organizations')->where('id', $this->organizationId)->value('public_id');
        $this->actingAs($super);
        useAppRole();
        $this->putJson('/api/v1/tenancy/platform-switch', ['organization' => $publicId])->assertSuccessful();
        nextRequest();

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', $this->settings);

        // Assert
        $response->assertForbidden();
        expect(storedSettings($this->organizationId))->toBe(['bn', 'optional']);
    });

    it('needs a known language and policy', function () {
        // Arrange
        signInForSettings($this->organizationId, 'organization.admin');

        // Act
        $response = $this->putJson('/api/v1/tenancy/settings', ['default_locale' => 'fr', 'location_tracking_policy' => 'always']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['default_locale', 'location_tracking_policy']);
    });
});
