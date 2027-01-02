<?php

/**
 * The license page of the platform and what the license allows (Phase 11G).
 * The license of the tests is for localhost.
 */

use App\Actions\Buildings\ManageBuildings;
use App\Actions\Buildings\ManageFlats;
use App\Actions\Organizations\CreateOrganization;
use App\Actions\Tenancy\InviteMember;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Licensing\LicenseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->superAdmin = function (): User {
        $user = User::factory()->withTwoFactor()->create();
        DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

        return $user;
    };
    $this->signIn = function (?User $user = null): void {
        $this->actingAs($user ?? ($this->superAdmin)());
        useAppRole();
    };
});

describe('the license page', function () {
    it('tells what the license says and how much of it is used', function () {
        // Arrange
        TestRecords::building(TestRecords::organization());
        TestLicense::install($this->app, ['limits' => ['buildings' => 500]]);
        ($this->signIn)();

        // Act
        $response = $this->getJson('/api/v1/platform/license');

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.site', 'localhost')->assertJsonPath('data.license.number', 'DEV-TEST')
            ->assertJsonPath('data.usage.1.kind', 'buildings')->assertJsonPath('data.usage.1.limit', 500);
        expect($response->json('data.usage.1.used'))->toBeGreaterThan(0);
    });

    it('is refused to an organization admin', function (string $method) {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), 'organization.admin');
        ($this->signIn)($user);

        // Act
        $response = $this->json($method, '/api/v1/platform/license', ['document' => TestLicense::document()]);

        // Assert
        $response->assertForbidden();
    })->with(['GET', 'PUT']);

    it('installs a new license while the installation is locked', function () {
        // Arrange
        TestLicense::install($this->app, TestLicense::expired());
        ($this->signIn)();

        // Act
        $response = $this->putJson('/api/v1/platform/license', ['document' => TestLicense::document(['license_no' => 'LIC-NEW'])]);

        // Assert
        $response->assertOk()->assertJsonPath('data.works', true)->assertJsonPath('data.license.number', 'LIC-NEW');
        expect(DB::table('audit_logs')->where('action', 'platform.license_install')->value('reason'))->toBe('LIC-NEW');
    });

    it('keeps the license there is when the new one is no good', function (Closure $document, string $message) {
        // Arrange
        ($this->signIn)();

        // Act
        $response = $this->putJson('/api/v1/platform/license', ['document' => $document()]);

        // Assert
        $response->assertJsonValidationErrors(['document' => __($message, ['domains' => 'other.example'])]);
        expect($this->app->make(LicenseState::class)->check()->license?->licenseNo)->toBe('DEV-TEST');
    })->with([
        'not a license' => [fn () => '{"payload": {}}', 'license.not_ours'],
        'changed after signing' => [fn () => str_replace('DEV-TEST', 'DEV-MINE', TestLicense::document()), 'license.not_ours'],
        'for another domain' => [fn () => TestLicense::document(['domains' => ['other.example']]), 'license.other_domain'],
    ]);
});

describe('the domain of the license', function () {
    it('locks an installation that runs elsewhere', function () {
        // Arrange
        TestLicense::install($this->app, ['domains' => ['other.example']]);

        // Act
        $works = $this->app->make(LicenseState::class)->allowsOperation();

        // Assert
        expect($works)->toBeFalse();
    });
});

describe('the end of the license', function () {
    it('is told a month ahead, grace included', function (int $daysLeft, ?int $stopsIn) {
        // Arrange
        $this->travelTo('2027-01-02 12:00:00');
        TestLicense::install($this->app, ['valid_from' => '2026-06-01', 'valid_until' => now()->addDays($daysLeft)->toDateString(), 'offline_grace_days' => 14]);

        // Act
        $ends = $this->app->make(LicenseState::class)->endsSoon();

        // Assert
        expect($ends)->toBe($stopsIn === null ? null : now()->addDays($stopsIn)->toDateString());
    })->with(['ten days left' => [10, 24], 'two months left' => [60, null]]);
});

describe('the limits of the license', function () {
    it('refuses one more than it allows', function (string $kind, Closure $add) {
        // Arrange
        $organization = Organization::query()->findOrFail(TestRecords::organization());
        $building = Building::query()->findOrFail(TestRecords::building($organization->id));
        TestRecords::flat($building->id);
        User::factory()->create();
        TestLicense::install($this->app, ['limits' => [$kind => 1]]);

        // Act
        $adding = fn () => $add($organization, $building);

        // Assert
        expect($adding)->toThrow(ValidationException::class, __("license.full.{$kind}", ['limit' => 1]));
    })->with([
        'organizations' => ['organizations', fn () => app(CreateOrganization::class)->handle(['name' => 'X', 'code' => 'X1', 'organization_type' => 'gas_vendor'], 'x@example.com', null)],
        'buildings' => ['buildings', fn (Organization $organization) => app(ManageBuildings::class)->create($organization, ['code' => 'X1', 'name' => 'X'])],
        'flats' => ['flats', fn (Organization $organization, Building $building) => app(ManageFlats::class)->create($building, ['code' => 'X1'])],
        'users' => ['users', fn (Organization $organization) => app(InviteMember::class)->handle($organization, 'new@example.com', null, ['organization.admin'])],
    ]);
});
