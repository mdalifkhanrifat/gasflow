<?php

/**
 * Who lives in a flat over time (D80-6E, V7.49): occupancy.view in the
 * building lists it with the days the flat stood empty; occupancy.manage
 * places a customer of the organization, ends and cancels an occupancy.
 * Under row-level security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization(['organization_type' => 'building_owner']);
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->flatId = TestRecords::flat($this->buildingId);
    $this->customerId = TestRecords::customer($this->organizationId, ['full_name' => 'Nasrin Akter']);
    $buildingPublicId = DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
    $this->url = "/api/v1/buildings/{$buildingPublicId}/flats/{$this->flatId}/occupancies";
    $this->customer = customerPublicId($this->customerId);
});

dataset('occupancy layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function customerPublicId(int $customerId): string
{
    return (string) DB::table('customers')->where('id', $customerId)->value('public_id');
}

/**
 * An occupancy of the flat by the customer, from and until the days given.
 */
function placedOccupancy(int $flatId, int $customerId, string $from, ?string $until = null, bool $primary = false): int
{
    return TestRecords::occupancy($flatId, $from, ['customer_id' => $customerId, 'valid_to' => $until, 'is_primary_contact' => $primary]);
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function workOnOccupanciesAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): void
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

describe('the occupancies of a flat', function () {
    it('are listed newest first, with the customer and the flat', function (bool $rowLevelSecurity) {
        // Arrange
        placedOccupancy($this->flatId, $this->customerId, '2025-01-01', '2025-12-31');
        placedOccupancy($this->flatId, $this->customerId, '2026-01-01', primary: true);
        workOnOccupanciesAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.0.valid_from', '2026-01-01')
            ->assertJsonPath('data.0.customer.name', 'Nasrin Akter')->assertJsonPath('data.0.is_primary_contact', true)
            ->assertJsonPath('meta.flat', ['id' => $this->flatId, 'code' => DB::table('flats')->where('id', $this->flatId)->value('code')])
            ->assertJsonPath('meta.manages', true);
    })->with('occupancy layers');

    it('name the days the flat stood empty, leaving out cancelled ones', function () {
        // Arrange
        placedOccupancy($this->flatId, $this->customerId, '2025-01-01', '2025-03-31');
        placedOccupancy($this->flatId, $this->customerId, '2025-02-01', '2025-04-30');
        $cancelled = placedOccupancy($this->flatId, $this->customerId, '2025-05-01', '2025-05-31');
        DB::table('flat_occupancies')->where('id', $cancelled)->update(['status' => 'cancelled']);
        placedOccupancy($this->flatId, $this->customerId, '2025-07-01', '2025-08-31');
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('meta.vacancies', [
            ['from' => '2025-05-01', 'to' => '2025-06-30'],
            ['from' => '2025-09-01', 'to' => null],
        ]);
    });

    it('are not found without occupancy.view', function () {
        // Arrange
        workOnOccupanciesAs('building.caretaker', $this->organizationId, $this->buildingId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    });

    it('of a flat in another building are not found', function () {
        // Arrange
        $otherFlat = TestRecords::flat(TestRecords::building($this->organizationId));
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson(str_replace("/flats/{$this->flatId}/", "/flats/{$otherFlat}/", $this->url));

        // Assert
        $response->assertNotFound();
    });
});

describe('placing a customer', function () {
    it('adds an occupancy of the organization\'s customer', function (bool $rowLevelSecurity) {
        // Arrange
        workOnOccupanciesAs('building.manager', $this->organizationId, $this->buildingId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, [
            'customer' => $this->customer, 'occupancy_type' => 'tenant',
            'valid_from' => '2026-01-01', 'is_primary_contact' => true,
        ]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.customer.name', 'Nasrin Akter')
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.is_primary_contact', true);
    })->with('occupancy layers');

    it('takes only a customer of the organization', function () {
        // Arrange
        $stranger = customerPublicId(TestRecords::customer(TestRecords::organization()));
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, ['customer' => $stranger, 'occupancy_type' => 'tenant', 'valid_from' => '2026-01-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('customer');
    });

    it('allows one primary contact at a time', function () {
        // Arrange
        placedOccupancy($this->flatId, $this->customerId, '2026-01-01', primary: true);
        $other = customerPublicId(TestRecords::customer($this->organizationId));
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson($this->url, [
            'customer' => $other, 'occupancy_type' => 'authorized_contact',
            'valid_from' => '2026-03-01', 'is_primary_contact' => true,
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('is_primary_contact');
    });

    it('lets a building_manager grantee place its own customer only', function () {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => 'building_manager']);
        $own = customerPublicId(TestRecords::customer($granteeId));
        workOnOccupanciesAs('organization.admin', $granteeId);

        // Act
        $ownPlaced = test()->postJson($this->url, ['customer' => $own, 'occupancy_type' => 'tenant', 'valid_from' => '2026-01-01']);
        $ownerPlaced = test()->postJson($this->url, ['customer' => $this->customer, 'occupancy_type' => 'tenant', 'valid_from' => '2026-01-01']);

        // Assert
        $ownPlaced->assertCreated();
        $ownerPlaced->assertUnprocessable()->assertJsonValidationErrors('customer');
    });

    it('is not for a reader', function () {
        // Arrange
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => 'read_only']);
        $own = customerPublicId(TestRecords::customer($granteeId));
        workOnOccupanciesAs('organization.admin', $granteeId);

        // Act
        $list = test()->getJson($this->url);
        $write = test()->postJson($this->url, ['customer' => $own, 'occupancy_type' => 'tenant', 'valid_from' => '2026-01-01']);

        // Assert
        $list->assertOk()->assertJsonPath('meta.manages', false);
        $write->assertNotFound();
    });
});

describe('closing an occupancy', function () {
    it('ends it on a last day, once', function (bool $rowLevelSecurity) {
        // Arrange
        $id = placedOccupancy($this->flatId, $this->customerId, '2026-01-01');
        workOnOccupanciesAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $ended = test()->putJson("{$this->url}/{$id}/status", ['status' => 'ended', 'valid_to' => '2026-06-30']);
        $again = test()->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled']);

        // Assert
        $ended->assertOk()->assertJsonPath('data.status', 'ended')->assertJsonPath('data.valid_to', '2026-06-30');
        $again->assertUnprocessable()->assertJsonValidationErrors('status');
    })->with('occupancy layers');

    it('keeps a last day written when it was placed', function () {
        // Arrange
        $id = placedOccupancy($this->flatId, $this->customerId, '2026-01-01', '2026-06-30');
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $moved = test()->putJson("{$this->url}/{$id}/status", ['status' => 'ended', 'valid_to' => '2026-07-31']);
        $ended = test()->putJson("{$this->url}/{$id}/status", ['status' => 'ended']);

        // Assert
        $moved->assertUnprocessable()->assertJsonValidationErrors('valid_to');
        $ended->assertOk()->assertJsonPath('data.valid_to', '2026-06-30');
    });

    it('cancels one entered by mistake and frees its primary contact', function () {
        // Arrange
        $id = placedOccupancy($this->flatId, $this->customerId, '2026-01-01', primary: true);
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $cancelled = test()->putJson("{$this->url}/{$id}/status", ['status' => 'cancelled']);
        $placed = test()->postJson($this->url, [
            'customer' => $this->customer, 'occupancy_type' => 'tenant',
            'valid_from' => '2026-01-01', 'is_primary_contact' => true,
        ]);

        // Assert
        $cancelled->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.is_primary_contact', false);
        $placed->assertCreated();
    });

    it('of another flat is not found', function () {
        // Arrange
        $other = TestRecords::occupancy(TestRecords::flat($this->buildingId), '2026-01-01');
        workOnOccupanciesAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson("{$this->url}/{$other}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertNotFound();
    });
});
