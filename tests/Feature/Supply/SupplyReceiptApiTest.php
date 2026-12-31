<?php

/**
 * The gas supply receipts of a building (D80-7G, V7.58): entered, recorded,
 * verified and cancelled by its gas vendor, seen by nobody else, and what was
 * paid only by those who write them (owner, 2026-12-31). Under row-level
 * security and by the application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    [$this->ownerId, $this->vendorId] = [TestRecords::organization(), TestRecords::organization()];
    $this->buildingId = TestRecords::building($this->ownerId);
    TestRecords::accessGrant($this->buildingId, $this->vendorId, ['access_role' => 'gas_vendor']);
    TestRecords::buildingSubscription(['building_id' => $this->buildingId, 'plan_version_id' => TestRecords::activePlanVersion(features: ['module.gas_supply'])]);
    $this->assignmentId = TestRecords::vendorAssignment($this->buildingId, '2026-01-01', ['vendor_organization_id' => $this->vendorId]);
    $this->building = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id');
    $this->url = $this->building.'/gas-supply-receipts';
});

dataset('supply layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/** A member of the organization with an organization role, or a building role in the building. */
function supplyMember(string $role, int $organizationId, int $buildingId): User
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    str_starts_with($role, 'building.')
        ? TestRecords::buildingRole($membershipId, $buildingId, $role)
        : TestRecords::membershipRole($membershipId, $role);

    return $user;
}

/** Signs the user in as a new request of the organization. */
function supplyAs(User $user, int $organizationId, bool $rowLevelSecurity = true): void
{
    nextRequest();
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function purchase(array $overrides = []): array
{
    return [
        'supply_no' => 'GS-1', 'supplier_name' => 'Titas Gas', 'supplier_reference' => 'INV-77', 'supply_date' => '2026-10-05',
        'quantity' => '1000.555', 'unit_cost' => '40.1234', 'notes' => 'First tanker', ...$overrides,
    ];
}

describe('entering a receipt', function () {
    it('makes a draft with the total worked out', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        supplyAs(supplyMember($role, $this->vendorId, $this->buildingId), $this->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, purchase());

        // Assert
        $response->assertCreated()->assertJson(['data' => [
            'supply_no' => 'GS-1', 'supplier_name' => 'Titas Gas', 'supplier_reference' => 'INV-77', 'supply_date' => '2026-10-05',
            'quantity' => '1000.555', 'unit_cost' => '40.1234', 'total_cost' => '40145.67', 'currency' => 'BDT',
            'notes' => 'First tanker', 'status' => 'draft', 'recorded_by' => null,
        ]]);
    })->with(['organization.admin', 'building.manager'])->with('supply layers');

    it('is not found by whoever may not write one', function (string $role, string $organization, bool $rowLevelSecurity) {
        // Arrange
        $organizationId = $organization === 'vendor' ? $this->vendorId : $this->ownerId;
        supplyAs(supplyMember($role, $organizationId, $this->buildingId), $organizationId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, []);

        // Assert
        $response->assertNotFound();
    })->with(['vendor staff' => ['organization.vendor_staff', 'vendor'], 'the owner of the building' => ['organization.admin', 'owner']])->with('supply layers');

    it('is not found without module.gas_supply in the plan', function () {
        // Arrange
        $buildingId = TestRecords::building($this->vendorId);
        TestRecords::buildingSubscription(['building_id' => $buildingId, 'plan_version_id' => TestRecords::activePlanVersion(features: ['module.billing'])]);
        TestRecords::vendorAssignment($buildingId, '2026-01-01', ['vendor_organization_id' => $this->vendorId]);
        $url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $buildingId)->value('public_id').'/gas-supply-receipts';
        supplyAs(supplyMember('organization.admin', $this->vendorId, $buildingId), $this->vendorId);

        // Act
        $response = test()->postJson($url, purchase());

        // Assert
        $response->assertNotFound();
        test()->getJson($url)->assertOk()->assertJsonPath('meta.manages', false);
    });

    it('refuses what cannot be right', function (array $wrong, string $field) {
        // Arrange
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->postJson($this->url, purchase($wrong));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrorFor($field);
    })->with([
        'a day to come' => fn () => [['supply_date' => now('Asia/Dhaka')->addDay()->toDateString()], 'supply_date'],
        'a day before the assignment' => [['supply_date' => '2025-12-31'], 'supply_date'],
        'no gas' => [['quantity' => 0], 'quantity'],
        'more decimals than are kept' => [['quantity' => '1.2345'], 'quantity'],
        'a negative price' => [['unit_cost' => -1], 'unit_cost'],
        'no supplier' => [['supplier_name' => ''], 'supplier_name'],
    ]);

    it('refuses a number used in the building, also by a vendor out of sight', function (bool $rowLevelSecurity) {
        // Arrange
        $earlierId = TestRecords::vendorAssignment($this->buildingId, '2025-01-01', ['valid_to' => '2025-12-31', 'status' => 'ended']);
        TestRecords::gasSupplyReceipt($earlierId, ['supply_no' => 'GS-1', 'supply_date' => '2025-10-05']);
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->postJson($this->url, purchase());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['supply_no' => __('supply.number_taken')]);
    })->with('supply layers');
});

describe('changing a receipt', function () {
    it('replaces the details of a draft', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt($this->assignmentId);
        supplyAs(supplyMember('building.manager', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->putJson("{$this->url}/{$id}", purchase(['quantity' => 10, 'unit_cost' => 5]));

        // Assert
        $response->assertOk()->assertJsonPath('data.supply_no', 'GS-1')->assertJsonPath('data.total_cost', '50.00');
    });

    it('is refused once it is recorded', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt($this->assignmentId, ['status' => 'recorded']);
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->putJson("{$this->url}/{$id}", purchase());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['receipt' => __('supply.receipt_fixed')]);
    });

    it('does not find a receipt of another vendor', function (string $path, array $body, bool $rowLevelSecurity) {
        // Arrange
        $earlierId = TestRecords::vendorAssignment($this->buildingId, '2025-01-01', ['valid_to' => '2025-12-31', 'status' => 'ended']);
        $id = TestRecords::gasSupplyReceipt($earlierId, ['supply_date' => '2025-10-05']);
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->putJson("{$this->url}/{$id}{$path}", $body);

        // Assert
        $response->assertNotFound();
    })->with(['its details' => ['', []], 'its status' => ['/status', ['status' => 'recorded']]])->with('supply layers');
});

describe('moving a receipt', function () {
    it('is recorded by a manager and verified by the admin', function (bool $rowLevelSecurity) {
        // Arrange
        $id = TestRecords::gasSupplyReceipt($this->assignmentId);
        $manager = supplyMember('building.manager', $this->vendorId, $this->buildingId);
        $admin = supplyMember('organization.admin', $this->vendorId, $this->buildingId);

        // Act
        supplyAs($manager, $this->vendorId, $rowLevelSecurity);
        $recorded = test()->putJson("{$this->url}/{$id}/status", ['status' => 'recorded']);
        $refused = test()->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);
        supplyAs($admin, $this->vendorId, $rowLevelSecurity);
        $verified = test()->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $recorded->assertOk()->assertJsonPath('data.status', 'recorded')->assertJsonPath('data.recorded_by.id', $manager->public_id);
        $refused->assertForbidden();
        $verified->assertOk()->assertJsonPath('data.status', 'verified')->assertJsonPath('data.recorded_by.id', $manager->public_id);
    })->with('supply layers');

    it('is not verified by whoever recorded it', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt($this->assignmentId);
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId);
        test()->putJson("{$this->url}/{$id}/status", ['status' => 'recorded'])->assertOk();

        // Act
        $response = test()->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('supply.receipt_own')]);
    });

    it('is cancelled with a reason, once recorded only by the admin', function () {
        // Arrange
        [$draftId, $recordedId] = [TestRecords::gasSupplyReceipt($this->assignmentId), TestRecords::gasSupplyReceipt($this->assignmentId, ['status' => 'recorded'])];
        $manager = supplyMember('building.manager', $this->vendorId, $this->buildingId);
        $admin = supplyMember('organization.admin', $this->vendorId, $this->buildingId);

        // Act
        supplyAs($manager, $this->vendorId);
        $silent = test()->putJson("{$this->url}/{$draftId}/status", ['status' => 'cancelled']);
        $draft = test()->putJson("{$this->url}/{$draftId}/status", ['status' => 'cancelled', 'reason' => 'Entered twice']);
        $refused = test()->putJson("{$this->url}/{$recordedId}/status", ['status' => 'cancelled', 'reason' => 'Wrong']);
        supplyAs($admin, $this->vendorId);
        $recorded = test()->putJson("{$this->url}/{$recordedId}/status", ['status' => 'cancelled', 'reason' => 'Wrong']);

        // Assert
        $silent->assertUnprocessable()->assertJsonValidationErrors(['reason' => __('supply.receipt_reason_needed')]);
        $draft->assertOk()->assertJsonPath('data.status', 'cancelled');
        $refused->assertForbidden();
        $recorded->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('does not skip a step', function () {
        // Arrange
        $id = TestRecords::gasSupplyReceipt($this->assignmentId);
        supplyAs(supplyMember('organization.admin', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->putJson("{$this->url}/{$id}/status", ['status' => 'verified']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('supply.receipt_move_refused')]);
    });
});

describe('the receipts of a building', function () {
    it('show what was paid only to those who write them', function (string $role, ?string $cost, bool $rowLevelSecurity) {
        // Arrange
        TestRecords::gasSupplyReceipt($this->assignmentId);
        supplyAs(supplyMember($role, $this->vendorId, $this->buildingId), $this->vendorId, $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.0.quantity', '1000.000')
            ->assertJsonPath('data.0.unit_cost', $cost === null ? null : '40.0000')->assertJsonPath('data.0.total_cost', $cost)
            ->assertJsonPath('meta.shows_costs', $cost !== null)->assertJsonPath('meta.manages', $cost !== null);
    })->with([
        'the admin' => ['organization.admin', '40000.00'], 'a manager' => ['building.manager', '40000.00'],
        'vendor staff' => ['organization.vendor_staff', null],
    ])->with('supply layers');

    it('are not sorted by what was paid', function () {
        // Arrange
        supplyAs(supplyMember('organization.vendor_staff', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->getJson($this->url.'?sort=unit_cost');

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrorFor('sort');
    });

    it('are none for the owner of the building', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::gasSupplyReceipt($this->assignmentId);
        supplyAs(supplyMember('organization.admin', $this->ownerId, $this->buildingId), $this->ownerId, $rowLevelSecurity);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.manages', false);
    })->with('supply layers');

    it('are not found without gas_supply.view', function () {
        // Arrange
        supplyAs(supplyMember('building.caretaker', $this->vendorId, $this->buildingId), $this->vendorId);

        // Act
        $response = test()->getJson($this->url);

        // Assert
        $response->assertNotFound();
    });
});

describe('the reconciliation of a period', function () {
    it('names the supplied gas only to its vendor', function (string $organization, ?array $supplied, bool $rowLevelSecurity) {
        // Arrange
        [$periodId] = TestRecords::reconcilablePeriod($this->buildingId, 10);
        foreach ([['verified', 60], ['recorded', 25], ['draft', 7]] as [$status, $quantity]) {
            $id = TestRecords::gasSupplyReceipt($this->assignmentId, ['quantity' => $quantity, 'total_cost' => $quantity * 40, 'status' => $status === 'draft' ? 'draft' : 'recorded']);
            DB::table('gas_supply_receipts')->where('id', $id)->update(['status' => $status]);
        }
        TestRecords::gasSupplyReceipt($this->assignmentId, ['supply_date' => '2026-09-30', 'status' => 'recorded']);
        $organizationId = $organization === 'vendor' ? $this->vendorId : $this->ownerId;
        supplyAs(supplyMember('organization.admin', $organizationId, $this->buildingId), $organizationId, $rowLevelSecurity);

        // Act
        $response = test()->getJson("{$this->building}/reading-periods/{$periodId}/reconciliation");

        // Assert
        $response->assertOk()->assertJsonPath('data.supplied', $supplied);
    })->with([
        'the vendor' => ['vendor', ['verified' => '60.000', 'unverified' => '25.000']], 'the owner' => ['owner', null],
    ])->with('supply layers');
});
