<?php

/**
 * The Organizations API (D64-2, D65-2): the platform super admin creates an
 * organization and invites its first admin in one action; the list shows
 * the organizations a user created or works in; an organization's profile
 * is edited only as the request's organization.
 */

use App\Models\User;
use App\Notifications\Tenancy\MembershipInvitation;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

beforeEach(function () {
    Notification::fake();
});

function superAdmin(): User
{
    $super = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $super->id, 'role_id' => TestRecords::roleId('platform.super_admin')]);

    return $super;
}

/**
 * @param  array<string, mixed>  $body
 */
function createOrganization(array $body = []): TestResponse
{
    return test()->postJson('/api/v1/organizations', $body + [
        'name' => 'Padma Gas Services',
        'code' => 'PADMA-GAS',
        'organization_type' => 'gas_vendor',
        'admin_email' => 'first-admin@padma.test',
        'admin_name' => 'Rahim',
    ]);
}

describe('creating an organization', function () {
    it('makes an active organization', function () {
        // Arrange
        $this->actingAs(superAdmin());
        useAppRole();

        // Act
        createOrganization()->assertCreated()->assertJsonPath('data.code', 'PADMA-GAS');

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('organizations')->where('code', 'PADMA-GAS')->value('status'))->toBe('active');
    });

    it('invites its first admin', function () {
        // Arrange
        $this->actingAs(superAdmin());
        useAppRole();

        // Act
        createOrganization();

        // Assert
        DB::statement('RESET ROLE');
        $roles = DB::table('organization_memberships as m')
            ->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('membership_roles as mr', 'mr.membership_id', '=', 'm.id')
            ->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('o.code', 'PADMA-GAS')
            ->get(['u.email', 'm.status', 'r.code'])->map(fn ($row) => [$row->email, $row->status, $row->code])->all();
        expect($roles)->toBe([['first-admin@padma.test', 'invited', 'organization.admin']]);
        Notification::assertSentTimes(MembershipInvitation::class, 1);
    });

    it('is refused to an organization admin', function () {
        // Arrange
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership(TestRecords::organization(), $admin->id), 'organization.admin');
        $this->actingAs($admin);
        useAppRole();

        // Act
        $response = createOrganization();

        // Assert
        $response->assertForbidden();
    });

    it('needs a code nobody has', function () {
        // Arrange
        TestRecords::organization(['code' => 'PADMA-GAS']);
        $this->actingAs(superAdmin());

        // Act
        $response = createOrganization();

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('code');
    });
});

describe('the list', function () {
    it('shows the super admin the organizations they created, and no other', function () {
        // Arrange
        TestRecords::organization(['code' => 'SOMEONE-ELSE']);
        $this->actingAs(superAdmin());
        useAppRole();
        createOrganization();
        nextRequest();

        // Act
        $codes = array_column($this->getJson('/api/v1/organizations')->assertOk()->json('data'), 'code');

        // Assert
        expect($codes)->toBe(['PADMA-GAS']);
    });

    it('shows a member the organizations they work in', function () {
        // Arrange
        $member = User::factory()->create();
        TestRecords::membership(TestRecords::organization(['code' => 'MINE', 'name' => 'Mine']), $member->id);
        TestRecords::organization(['code' => 'NOT-MINE']);
        $this->actingAs($member);
        useAppRole();

        // Act
        $codes = array_column($this->getJson('/api/v1/organizations')->assertOk()->json('data'), 'code');

        // Assert
        expect($codes)->toBe(['MINE']);
    });

    it('leaves out an organization the member was removed from', function () {
        // Arrange
        $member = User::factory()->create();
        TestRecords::membership(TestRecords::organization(['code' => 'FORMER']), $member->id, 'revoked');
        $this->actingAs($member);

        // Act
        $codes = array_column($this->getJson('/api/v1/organizations')->json('data'), 'code');

        // Assert
        expect($codes)->toBe([]);
    });

    it('is searched by name', function () {
        // Arrange
        $member = User::factory()->create();
        TestRecords::membership(TestRecords::organization(['code' => 'ALPHA', 'name' => 'Alpha Gas']), $member->id);
        TestRecords::membership(TestRecords::organization(['code' => 'BETA', 'name' => 'Beta Towers']), $member->id);
        $this->actingAs($member);
        useAppRole();

        // Act
        $codes = array_column($this->getJson('/api/v1/organizations?search=towers')->json('data'), 'code');

        // Assert
        expect($codes)->toBe(['BETA']);
    });
});

describe('editing the profile', function () {
    beforeEach(function () {
        $this->organizationId = TestRecords::organization(['name' => 'Old name']);
        $this->publicId = (string) DB::table('organizations')->where('id', $this->organizationId)->value('public_id');
        $this->profile = ['name' => 'New name', 'phone' => '01711000000', 'default_locale' => 'bn'];
    });

    it('is done by an admin of the request\'s organization', function () {
        // Arrange
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($this->organizationId, $admin->id), 'organization.admin');
        $this->actingAs($admin)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $this->putJson("/api/v1/organizations/{$this->publicId}", $this->profile)->assertOk()->assertJsonPath('data.name', 'New name');

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('organizations')->where('id', $this->organizationId)->value('phone'))->toBe('01711000000');
    });

    it('is refused to a member without organization.update', function () {
        // Arrange
        $staff = User::factory()->create();
        TestRecords::membershipRole(TestRecords::membership($this->organizationId, $staff->id), 'organization.vendor_staff');
        $this->actingAs($staff)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $response = $this->putJson("/api/v1/organizations/{$this->publicId}", $this->profile);

        // Assert
        $response->assertForbidden();
    });
});
