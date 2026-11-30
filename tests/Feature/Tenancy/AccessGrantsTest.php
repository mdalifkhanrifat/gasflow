<?php

/**
 * Building access grants through the API (Tenancy & Building Access): the
 * grants an organization gave or received (building_access.view), with the
 * other side named (D67); a grant of an own building to an organization
 * named by its public id (building_access.grant); revoking it
 * (building_access.revoke), final (D68-2). Under row-level security.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->owner = TestRecords::organization(['name' => 'Lake View Owners']);
    $this->grantee = TestRecords::organization(['name' => 'Northstar Gas']);
    $this->granteePublicId = (string) DB::table('organizations')->where('id', $this->grantee)->value('public_id');
    $this->building = TestRecords::building($this->owner, ['name' => 'Lake View Tower']);
    $this->buildingPublicId = (string) DB::table('buildings')->where('id', $this->building)->value('public_id');
    $this->admin = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($this->owner, $this->admin->id), 'organization.admin');
    $this->granteeAdmin = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($this->grantee, $this->granteeAdmin->id), 'organization.admin');
});

function actInOrganization(User $user, int $organizationId): void
{
    test()->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    useAppRole();
}

/**
 * @return array<string, mixed>
 */
function grantRow(int $grantId): array
{
    DB::statement('RESET ROLE');

    return (array) DB::table('building_access_grants')->where('id', $grantId)->first();
}

describe('the list', function () {
    it('shows the owner its grant with the grantee named', function () {
        // Arrange
        TestRecords::accessGrant($this->building, $this->grantee);
        actInOrganization($this->admin, $this->owner);

        // Act
        $row = $this->getJson('/api/v1/tenancy/access-grants')->assertOk()->json('data.0');

        // Assert
        expect([$row['direction'], $row['partner'], $row['building']['name'], $row['status']])
            ->toBe(['given', ['id' => $this->granteePublicId, 'name' => 'Northstar Gas'], 'Lake View Tower', 'active']);
    });

    it('shows the grantee the grant it received with the owner named', function () {
        // Arrange
        TestRecords::accessGrant($this->building, $this->grantee);
        actInOrganization($this->granteeAdmin, $this->grantee);

        // Act
        $row = $this->getJson('/api/v1/tenancy/access-grants')->assertOk()->json('data.0');

        // Assert
        expect([$row['direction'], $row['partner']['name'], $row['building']['name']])
            ->toBe(['received', 'Lake View Owners', 'Lake View Tower']);
    });

    it('leaves out the grants of other organizations', function (bool $rowLevelSecurity) {
        // Arrange
        $other = TestRecords::organization();
        TestRecords::accessGrant(TestRecords::building($other), TestRecords::organization());
        TestRecords::accessGrant($this->building, $this->grantee);
        $this->actingAs($this->admin)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->owner, 'building_id' => null]]);
        if ($rowLevelSecurity) {
            useAppRole();
        }

        // Act
        $total = $this->getJson('/api/v1/tenancy/access-grants')->json('meta.total');

        // Assert
        expect($total)->toBe(1);
    })->with(['under row-level security' => [true], 'by the application alone' => [false]]);

    it('is searched by the other side\'s name', function () {
        // Arrange
        TestRecords::accessGrant($this->building, $this->grantee);
        TestRecords::accessGrant($this->building, TestRecords::organization(['name' => 'Eastern Meters']));
        actInOrganization($this->admin, $this->owner);

        // Act
        $names = array_column(array_column($this->getJson('/api/v1/tenancy/access-grants?search=eastern')->json('data'), 'partner'), 'name');

        // Assert
        expect($names)->toBe(['Eastern Meters']);
    });

    it('is refused without building_access.view', function () {
        // Arrange
        $member = User::factory()->create();
        TestRecords::membership($this->owner, $member->id);
        actInOrganization($member, $this->owner);

        // Act
        $response = $this->getJson('/api/v1/tenancy/access-grants');

        // Assert
        $response->assertForbidden();
    });
});

describe('a new grant', function () {
    it('gives an own building to the organization of a public id', function () {
        // Arrange
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $this->granteePublicId,
            'access_role' => 'gas_vendor', 'valid_from' => '2026-12-01', 'valid_to' => '2027-11-30',
        ]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.partner.name', 'Northstar Gas');
        $row = grantRow($response->json('data.id'));
        expect([$row['grantee_organization_id'], $row['granted_by'], $row['valid_to']])->toBe([$this->grantee, $this->admin->id, '2027-11-30']);
    });

    it('refuses an unknown organization', function () {
        // Arrange
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => '01aaaaaaaaaaaaaaaaaaaaaaaa', 'access_role' => 'gas_vendor', 'valid_from' => '2026-12-01',
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['grantee' => 'এই আইডির কোনো প্রতিষ্ঠান নেই।']);
    });

    it('refuses the own organization', function () {
        // Arrange
        $ownPublicId = (string) DB::table('organizations')->where('id', $this->owner)->value('public_id');
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $ownPublicId, 'access_role' => 'gas_vendor', 'valid_from' => '2026-12-01',
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['grantee' => 'নিজের প্রতিষ্ঠানকে নিজের ভবনের অনুমতি দেওয়া যায় না।']);
    });

    it('refuses a building the organization does not own', function () {
        // Arrange: the grantee works in the building but does not own it
        TestRecords::accessGrant($this->building, $this->grantee);
        $thirdPublicId = (string) DB::table('organizations')->where('id', TestRecords::organization())->value('public_id');
        actInOrganization($this->granteeAdmin, $this->grantee);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $thirdPublicId, 'access_role' => 'auditor', 'valid_from' => '2026-12-01',
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['building' => 'এই ভবনটি আপনার প্রতিষ্ঠানে পাওয়া যায় না।']);
    });

    it('refuses days overlapping a running grant of the same role', function () {
        // Arrange
        TestRecords::accessGrant($this->building, $this->grantee, ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $this->granteePublicId, 'access_role' => 'gas_vendor', 'valid_from' => '2026-12-31',
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['valid_from' => 'এই দিনগুলোতে এই প্রতিষ্ঠানের ভবনে এই অনুমতি আগে থেকেই আছে।']);
    });

    it('accepts the day after a running grant ends', function () {
        // Arrange
        TestRecords::accessGrant($this->building, $this->grantee, ['valid_from' => '2026-01-01', 'valid_to' => '2026-12-31']);
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $this->granteePublicId, 'access_role' => 'gas_vendor', 'valid_from' => '2027-01-01',
        ]);

        // Assert
        $response->assertCreated();
    });

    it('is refused without building_access.grant', function () {
        // Arrange
        $staff = User::factory()->create();
        TestRecords::membershipRole(TestRecords::membership($this->owner, $staff->id), 'organization.vendor_staff');
        actInOrganization($staff, $this->owner);

        // Act
        $response = $this->postJson('/api/v1/tenancy/access-grants', [
            'building' => $this->buildingPublicId, 'grantee' => $this->granteePublicId, 'access_role' => 'gas_vendor', 'valid_from' => '2026-12-01',
        ]);

        // Assert
        $response->assertForbidden();
    });
});

describe('revoking', function () {
    it('ends the owner\'s grant', function () {
        // Arrange
        $grantId = TestRecords::accessGrant($this->building, $this->grantee);
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->putJson("/api/v1/tenancy/access-grants/{$grantId}", ['status' => 'revoked']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'revoked');
        expect(grantRow($grantId)['status'])->toBe('revoked');
    });

    it('is final', function () {
        // Arrange
        $grantId = TestRecords::accessGrant($this->building, $this->grantee, ['status' => 'revoked']);
        actInOrganization($this->admin, $this->owner);

        // Act
        $response = $this->putJson("/api/v1/tenancy/access-grants/{$grantId}", ['status' => 'revoked']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => 'এই অনুমতি আগেই শেষ হয়েছে।']);
    });

    it('is not the grantee\'s to do', function () {
        // Arrange
        $grantId = TestRecords::accessGrant($this->building, $this->grantee);
        actInOrganization($this->granteeAdmin, $this->grantee);

        // Act
        $response = $this->putJson("/api/v1/tenancy/access-grants/{$grantId}", ['status' => 'revoked']);

        // Assert
        $response->assertNotFound();
        expect(grantRow($grantId)['status'])->toBe('active');
    });
});
