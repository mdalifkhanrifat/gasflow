<?php

/**
 * The customers of an organization (D80-6C, D81): a holder of customer.view
 * in the organization or any of its buildings lists them, customer.manage
 * adds, changes and deletes them. Under row-level security and by the
 * application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->customerId = TestRecords::customer($this->organizationId, ['customer_code' => 'C-1', 'full_name' => 'Karim Uddin', 'phone' => '01700000001']);
    $this->url = '/api/v1/customers/'.DB::table('customers')->where('id', $this->customerId)->value('public_id');
});

dataset('customer layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in a new building of it.
 */
function workOnCustomersAs(string $role, int $organizationId, bool $rowLevelSecurity = true): void
{
    $user = User::factory()->withTwoFactor()->create();
    $membershipId = TestRecords::membership($organizationId, $user->id);
    str_starts_with($role, 'building.')
        ? TestRecords::buildingRole($membershipId, TestRecords::building($organizationId), $role)
        : TestRecords::membershipRole($membershipId, $role);
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function customerDetails(array $overrides = []): array
{
    return [...[
        'customer_code' => 'C-2', 'full_name' => 'Rahima Begum', 'phone' => '01700000002', 'email' => 'rahima@example.test',
        'address' => '12 Hill Road', 'preferred_locale' => 'en',
    ], ...$overrides];
}

describe('the customers of an organization', function () {
    it('are listed by name, without the deleted ones and other organizations\' ones', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::customer($this->organizationId, ['full_name' => 'Asma Akter']);
        DB::table('customers')->where('id', TestRecords::customer($this->organizationId))->delete();
        TestRecords::customer();
        workOnCustomersAs('organization.admin', $this->organizationId, $rowLevelSecurity);

        // Act
        $response = test()->getJson('/api/v1/customers');

        // Assert
        $response->assertOk()->assertJsonPath('data.*.full_name', ['Asma Akter', 'Karim Uddin']);
    })->with('customer layers');

    it('are found by phone', function () {
        // Arrange
        TestRecords::customer($this->organizationId, ['phone' => '01800000009']);
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson('/api/v1/customers?search=0170000');

        // Assert
        $response->assertOk()->assertJsonPath('data.*.customer_code', ['C-1']);
    });

    it('are shown to whoever holds customer.view in any building', function (string $role) {
        // Arrange
        workOnCustomersAs($role, $this->organizationId);

        // Act
        $response = test()->getJson('/api/v1/customers');

        // Assert
        $response->assertOk()->assertJsonCount(1, 'data');
    })->with(['building manager' => ['building.manager'], 'gas vendor staff' => ['organization.vendor_staff']]);

    it('are refused to a caretaker', function () {
        // Arrange
        workOnCustomersAs('building.caretaker', $this->organizationId);

        // Act
        $response = test()->getJson('/api/v1/customers');

        // Assert
        $response->assertForbidden();
    });
});

describe('a customer', function () {
    it('is added by the manager of a building', function () {
        // Arrange
        workOnCustomersAs('building.manager', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/customers', customerDetails());

        // Assert
        $response->assertCreated()->assertJson(['data' => [...customerDetails(), 'status' => 'active']]);
    });

    it('needs its details', function (array $overrides, string $field) {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/customers', customerDetails($overrides));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'a name' => [['full_name' => ''], 'full_name'],
        'a code of the organization not taken yet' => [['customer_code' => 'C-1'], 'customer_code'],
        'a real e-mail address' => [['email' => 'rahima'], 'email'],
        'a language of the app' => [['preferred_locale' => 'fr'], 'preferred_locale'],
    ]);

    it('may have a code another organization uses', function () {
        // Arrange
        TestRecords::customer(null, ['customer_code' => 'C-2']);
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->postJson('/api/v1/customers', customerDetails());

        // Assert
        $response->assertCreated();
    });

    it('is changed, keeping its code', function () {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->url, customerDetails(['customer_code' => 'C-1', 'phone' => null]));

        // Assert
        $response->assertOk()->assertJson(['data' => ['customer_code' => 'C-1', 'full_name' => 'Rahima Begum', 'phone' => null]]);
    });

    it('moves to another status', function (string $status) {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->putJson($this->url.'/status', ['status' => $status]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', $status);
    })->with(['inactive', 'blocked']);

    it('is deleted into the recycle bin', function () {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        test()->deleteJson($this->url)->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('customers')->where('id', $this->customerId)->value('is_deleted'))->toBeTrue();
    });

    it('is not deleted while living in a flat', function () {
        // Arrange
        TestRecords::occupancy(TestRecords::flat(TestRecords::building($this->organizationId)), '2026-01-01', ['customer_id' => $this->customerId]);
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson($this->url);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['customer' => __('customers.has_occupancy')]);
    });

    it('is deleted once its occupancy was cancelled', function () {
        // Arrange
        $occupancyId = TestRecords::occupancy(TestRecords::flat(TestRecords::building($this->organizationId)), '2026-01-01', ['customer_id' => $this->customerId]);
        DB::table('flat_occupancies')->where('id', $occupancyId)->update(['status' => 'cancelled']);
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->deleteJson($this->url);

        // Assert
        $response->assertNoContent();
    });
});

dataset('customer writes', [
    'change' => ['PUT', '', ['customer_code' => 'C-9', 'full_name' => 'Mine', 'preferred_locale' => 'bn']],
    'status' => ['PUT', '/status', ['status' => 'blocked']],
    'delete' => ['DELETE', '', []],
]);

describe('a write', function () {
    it('is refused to a reader', function (string $method, string $path, array $data, bool $rowLevelSecurity) {
        // Arrange
        workOnCustomersAs('organization.vendor_staff', $this->organizationId, $rowLevelSecurity);

        // Act
        $response = test()->json($method, $this->url.$path, $data);

        // Assert
        $response->assertForbidden();
    })->with('customer writes')->with('customer layers');

    it('does not find another organization\'s customer', function (string $method, string $path, array $data, bool $rowLevelSecurity) {
        // Arrange
        workOnCustomersAs('organization.admin', TestRecords::organization(), $rowLevelSecurity);

        // Act
        $response = test()->json($method, $this->url.$path, $data);

        // Assert
        $response->assertNotFound();
    })->with('customer writes')->with('customer layers');
});

describe('the phone of a customer', function () {
    it('is kept in one form', function (string $written) {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = $this->postJson('/api/v1/customers', customerDetails(['phone' => $written]));

        // Assert
        $response->assertCreated()->assertJsonPath('data.phone', '01712345678');
    })->with(['01712345678', '+880 1712-345678', '8801712345678', '০১৭১২৩৪৫৬৭৮']);

    it('is a mobile number', function (string $written) {
        // Arrange
        workOnCustomersAs('organization.admin', $this->organizationId);

        // Act
        $response = $this->postJson('/api/v1/customers', customerDetails(['phone' => $written]));

        // Assert
        $response->assertJsonValidationErrors(['phone' => __('customers.phone_format')]);
    })->with(['12345', '01212345678', '017123456789']);
});
