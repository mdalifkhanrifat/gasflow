<?php

/**
 * The gas vendors of a building over time (D80-6D, V7.48): ownership.view in
 * the building lists them; ownership.manage of the owner organization
 * assigns a vendor from the gas vendor directory, ends and cancels one.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->vendorId = TestRecords::organization(['name' => 'Titas Gas']);
    $this->assignmentId = TestRecords::vendorAssignment($this->buildingId, '2025-01-01', ['vendor_organization_id' => $this->vendorId]);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id').'/vendor-assignments';
});

dataset('vendor layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function vendorPublicId(int $organizationId): string
{
    return (string) DB::table('organizations')->where('id', $organizationId)->value('public_id');
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnVendorsAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    $buildingId === null
        ? TestRecords::membershipRole($membershipId, $role)
        : TestRecords::buildingRole($membershipId, $buildingId, $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

describe('the gas vendors of a building', function () {
    it('are listed newest first, with the vendor\'s name', function (bool $rowLevelSecurity) {
        // Arrange
        workOnVendorsAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.0.vendor.name', 'Titas Gas')
            ->assertJsonPath('data.0.status', 'active')->assertJsonPath('meta.manages', true);
    })->with('vendor layers');

    it('are read by the building manager and a grantee, who do not write them', function (string $role, bool $grantee) {
        // Arrange
        $organizationId = $this->organizationId;
        if ($grantee) {
            $organizationId = TestRecords::organization();
            TestRecords::accessGrant($this->buildingId, $organizationId, ['access_role' => 'building_manager']);
        }
        workOnVendorsAs($role, $organizationId, $grantee ? null : $this->buildingId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'ended', 'valid_to' => '2025-12-31']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    })->with(['building manager' => ['building.manager', false], 'grantee admin' => ['organization.admin', true]]);

    it('are not found by another organization', function (bool $rowLevelSecurity) {
        // Arrange
        workOnVendorsAs('organization.admin', TestRecords::organization(), rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    })->with('vendor layers');
});

describe('a new gas vendor', function () {
    it('takes over the day after the current one ends', function (bool $rowLevelSecurity) {
        // Arrange
        $next = vendorPublicId(TestRecords::organization(['name' => 'Bakhrabad Gas']));
        workOnVendorsAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, ['vendor' => $next, 'agreement_reference' => 'AG-7', 'valid_from' => '2026-03-01']);

        // Assert
        $response->assertCreated()->assertJsonPath('data.vendor.name', 'Bakhrabad Gas')->assertJsonPath('data.status', 'active');
        expect(DB::table('building_vendor_assignments')->where('id', $this->assignmentId)->first(['status', 'valid_to']))
            ->toEqual((object) ['status' => 'ended', 'valid_to' => '2026-02-28']);
    })->with('vendor layers');

    it('does not start on or before the current one', function () {
        // Arrange
        $other = vendorPublicId(TestRecords::organization());
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['vendor' => $other, 'valid_from' => '2025-01-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['valid_from' => __('buildings.vendor_overlap')]);
        test()->getJson($this->url)->assertJsonPath('data.*.status', ['active']);
    });

    it('is a known, active gas vendor', function (array $organization) {
        // Arrange
        $vendor = vendorPublicId(TestRecords::organization($organization));
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['vendor' => $vendor, 'valid_from' => '2026-03-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['vendor' => __('buildings.vendor_unknown')]);
    })->with([
        'not a gas vendor' => [['organization_type' => 'building_owner']],
        'suspended' => [['status' => 'suspended']],
    ]);
});

describe('a gas vendor assignment', function () {
    it('is ended on a day after it began, once', function () {
        // Arrange
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $early = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'ended', 'valid_to' => '2024-12-31']);
        $ended = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'ended', 'valid_to' => '2025-12-31']);
        $again = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'cancelled']);

        // Assert
        $early->assertUnprocessable()->assertJsonValidationErrors('valid_to');
        $ended->assertOk()->assertJsonPath('data.status', 'ended')->assertJsonPath('data.valid_to', '2025-12-31');
        $again->assertUnprocessable()->assertJsonValidationErrors(['status' => __('buildings.vendor_closed')]);
    });

    it('is cancelled while nothing uses it', function () {
        // Arrange
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.valid_to', null);
    });

    it('is not cancelled once a tariff uses it', function () {
        // Arrange
        TestRecords::tariffVersion($this->assignmentId, '2025-01-01');
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('buildings.vendor_in_use')]);
    });

    it('is not cancelled over receipts, seen or not (V7.58)', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::gasSupplyReceipt($this->assignmentId);
        workOnVendorsAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$this->assignmentId}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('buildings.vendor_in_use')]);
        test()->getJson($this->url)->assertJsonPath('data.*.status', ['active']);
    })->with('vendor layers');

    it('of another building is not found', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
        $url = '/api/v1/buildings/'.DB::table('buildings')->where('id', TestRecords::building($organizationId))->value('public_id').'/vendor-assignments';
        workOnVendorsAs('organization.admin', $organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$url}/{$this->assignmentId}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertNotFound();
    })->with('vendor layers');
});

describe('the gas vendor directory', function () {
    it('names the active gas vendors to the organization admin', function () {
        // Arrange
        TestRecords::organization(['name' => 'Asleep Gas', 'status' => 'suspended']);
        $titas = vendorPublicId($this->vendorId);
        workOnVendorsAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson('/api/v1/gas-vendors');

        // Assert
        $response->assertOk()->assertJsonFragment(['public_id' => $titas, 'name' => 'Titas Gas'])
            ->assertJsonMissing(['name' => 'Asleep Gas']);
    });

    it('is not for a building manager', function () {
        // Arrange
        workOnVendorsAs('building.manager', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->getJson('/api/v1/gas-vendors');

        // Assert
        $response->assertForbidden();
    });
});
