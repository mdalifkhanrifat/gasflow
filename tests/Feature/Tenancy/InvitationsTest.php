<?php

/**
 * Inviting people into an organization (D64-1, D65): an email with a signed
 * link (seven days) to the Vue page; a new person chooses a name and a
 * password, an existing user signs in first; accepting is the invitee's own
 * step. Everything runs under row-level security.
 */

use App\Models\User;
use App\Notifications\Tenancy\MembershipInvitation;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\TestRecords;

const INVITEE_EMAIL = 'karim@example.test';
const INVITEE_PASSWORD = 'a long and fresh password 2026';

beforeEach(function () {
    Notification::fake();
    $this->organizationId = TestRecords::organization(['name' => 'Northstar Gas']);
    $this->admin = User::factory()->withTwoFactor()->create();
    TestRecords::membershipRole(TestRecords::membership($this->organizationId, $this->admin->id), 'organization.admin');
});

/**
 * The admin's request in their organization, under row-level security.
 */
function asInvitingAdmin(): void
{
    test()->actingAs(test()->admin)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => test()->organizationId, 'building_id' => null]]);
    useAppRole();
}

/**
 * @param  array<string, mixed>  $body
 */
function invite(array $body = []): TestResponse
{
    return test()->postJson('/api/v1/tenancy/memberships', $body + ['email' => INVITEE_EMAIL, 'name' => 'Karim', 'roles' => ['organization.vendor_staff']]);
}

/**
 * The API path of the link in the last invitation email to that address.
 */
function invitationApiPath(string $email = INVITEE_EMAIL): string
{
    $url = '';
    Notification::assertSentTo(
        inviteeKey($email),
        MembershipInvitation::class,
        function (MembershipInvitation $notification, array $channels, object $notifiable) use (&$url): bool {
            $url = (string) $notification->toMail($notifiable)->actionUrl;

            return true;
        },
    );

    return '/api/v1/invitations/'.substr($url, strlen(rtrim((string) config('app.url'), '/').'/invitations/'));
}

/**
 * The invited user as the notification fake knows them (by key).
 */
function inviteeKey(string $email = INVITEE_EMAIL): User
{
    return (new User)->forceFill(['id' => invitedUserId($email)]);
}

function invitedUserId(string $email = INVITEE_EMAIL): int
{
    return (int) DB::scalar('select auth_user_id_for_email(?)', [$email]);
}

function membershipOf(int $userId): ?object
{
    DB::statement('RESET ROLE');

    return DB::table('organization_memberships')->where('organization_id', test()->organizationId)->where('user_id', $userId)->first();
}

describe('inviting a new person', function () {
    it('makes an invited user without a usable password', function () {
        // Arrange
        asInvitingAdmin();

        // Act
        invite()->assertCreated()->assertJsonPath('data.status', 'invited');

        // Assert
        DB::statement('RESET ROLE');
        $user = DB::table('users')->where('email', INVITEE_EMAIL)->first();
        expect([$user->name, $user->status])->toBe(['Karim', 'invited']);
    });

    it('makes an invited membership with its roles and inviter', function () {
        // Arrange
        asInvitingAdmin();

        // Act
        invite();

        // Assert
        $membership = membershipOf(invitedUserId());
        $roles = DB::table('membership_roles')->join('roles', 'roles.id', '=', 'membership_roles.role_id')
            ->where('membership_id', $membership->id)->pluck('roles.code')->all();
        expect([$membership->status, $membership->invited_by, $roles])->toBe(['invited', $this->admin->id, ['organization.vendor_staff']]);
    });

    it('emails a link to the Vue page on the configured address', function () {
        // Arrange
        asInvitingAdmin();

        // Act
        invite();

        // Assert
        Notification::assertSentTo(inviteeKey(), MembershipInvitation::class,
            fn (MembershipInvitation $notification, array $channels, object $notifiable) => str_starts_with(
                (string) $notification->toMail($notifiable)->actionUrl,
                rtrim((string) config('app.url'), '/').'/invitations/',
            ));
    });
});

describe('inviting', function () {
    it('adds an existing user of another organization without a new account', function () {
        // Arrange
        $existing = User::factory()->create(['email' => INVITEE_EMAIL]);
        TestRecords::membership(TestRecords::organization(), $existing->id);
        asInvitingAdmin();

        // Act
        invite()->assertCreated();

        // Assert
        expect(membershipOf($existing->id)?->status)->toBe('invited')
            ->and(DB::table('users')->where('email', INVITEE_EMAIL)->count())->toBe(1);
    });

    it('only sends a new link to someone already invited', function () {
        // Arrange
        asInvitingAdmin();
        invite();

        // Act
        invite()->assertCreated();

        // Assert
        DB::statement('RESET ROLE');
        expect(DB::table('organization_memberships')->where('user_id', invitedUserId())->count())->toBe(1);
        Notification::assertSentTimes(MembershipInvitation::class, 2);
    });

    it('invites a removed member again, with the new roles', function () {
        // Arrange
        $former = User::factory()->create(['email' => INVITEE_EMAIL]);
        $membershipId = TestRecords::membership($this->organizationId, $former->id, 'revoked');
        TestRecords::membershipRole($membershipId, 'organization.admin');
        asInvitingAdmin();

        // Act
        invite()->assertCreated();

        // Assert
        $membership = membershipOf($former->id);
        $roles = DB::table('membership_roles')->join('roles', 'roles.id', '=', 'membership_roles.role_id')
            ->where('membership_id', $membershipId)->pluck('roles.code')->all();
        expect([$membership->id, $membership->status, $membership->invited_by, $roles])
            ->toBe([$membershipId, 'invited', $this->admin->id, ['organization.vendor_staff']]);
    });

    it('refuses a member', function () {
        // Arrange
        asInvitingAdmin();

        // Act
        $response = invite(['email' => $this->admin->email]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('email');
    });

    it('refuses a role that is not an organization role', function () {
        // Arrange
        asInvitingAdmin();

        // Act
        $response = invite(['roles' => ['platform.super_admin']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('roles.0');
    });

    it('is refused to a member without membership.invite', function () {
        // Arrange
        $staff = User::factory()->create();
        TestRecords::membershipRole(TestRecords::membership($this->organizationId, $staff->id), 'organization.vendor_staff');
        $this->actingAs($staff)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $this->organizationId, 'building_id' => null]]);
        useAppRole();

        // Act
        $response = invite();

        // Assert
        $response->assertForbidden();
    });
});

describe('the link', function () {
    it('shows the organization and the email', function () {
        // Arrange
        asInvitingAdmin();
        invite();
        $path = invitationApiPath();
        auth()->logout();
        nextRequest();

        // Act
        $response = $this->getJson($path);

        // Assert
        $response->assertOk()->assertJsonPath('data.organization.name', 'Northstar Gas')
            ->assertJsonPath('data.email', INVITEE_EMAIL)->assertJsonPath('data.new_user', true);
    });

    it('is refused when changed', function () {
        // Arrange
        asInvitingAdmin();
        invite();
        $path = str_replace('user=', 'user=1', invitationApiPath());
        auth()->logout();
        nextRequest();

        // Act
        $response = $this->getJson($path);

        // Assert
        $response->assertForbidden();
    });

    it('expires after seven days', function () {
        // Arrange
        asInvitingAdmin();
        invite();
        $path = invitationApiPath();
        auth()->logout();
        nextRequest();
        $this->travel(8)->days();

        // Act
        $response = $this->getJson($path);

        // Assert
        $response->assertForbidden();
    });
});

describe('accepting as a new person', function () {
    beforeEach(function () {
        asInvitingAdmin();
        invite();
        $this->path = invitationApiPath();
        auth()->logout();
        nextRequest();
    });

    it('activates the account with the chosen name and password', function () {
        // Arrange: the invitation link

        // Act
        $this->putJson($this->path, ['name' => 'Karim Uddin', 'password' => INVITEE_PASSWORD, 'password_confirmation' => INVITEE_PASSWORD])
            ->assertNoContent();

        // Assert
        DB::statement('RESET ROLE');
        $user = DB::table('users')->where('email', INVITEE_EMAIL)->first();
        expect([$user->name, $user->status, $user->email_verified_at !== null, password_verify(INVITEE_PASSWORD, $user->password)])
            ->toBe(['Karim Uddin', 'active', true, true]);
    });

    it('activates the membership', function () {
        // Arrange: the invitation link

        // Act
        $this->putJson($this->path, ['name' => 'Karim', 'password' => INVITEE_PASSWORD, 'password_confirmation' => INVITEE_PASSWORD]);

        // Assert
        $membership = membershipOf(invitedUserId());
        expect($membership->status)->toBe('active')->and($membership->joined_at)->not->toBeNull();
    });

    it('signs the new user in', function () {
        // Arrange
        $this->putJson($this->path, ['name' => 'Karim', 'password' => INVITEE_PASSWORD, 'password_confirmation' => INVITEE_PASSWORD]);
        nextRequest();

        // Act
        $response = $this->getJson('/api/v1/me');

        // Assert
        $response->assertOk()->assertJsonPath('data.user.email', INVITEE_EMAIL);
    });

    it('needs a confirmed password', function () {
        // Arrange: the invitation link

        // Act
        $response = $this->putJson($this->path, ['name' => 'Karim', 'password' => INVITEE_PASSWORD, 'password_confirmation' => 'other']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('password');
    });

    it('works once', function () {
        // Arrange
        $this->putJson($this->path, ['name' => 'Karim', 'password' => INVITEE_PASSWORD, 'password_confirmation' => INVITEE_PASSWORD]);
        nextRequest();

        // Act
        $response = $this->getJson($this->path);

        // Assert
        $response->assertNotFound();
    });
});

describe('accepting as an existing user', function () {
    beforeEach(function () {
        $this->existing = User::factory()->create(['email' => INVITEE_EMAIL]);
        asInvitingAdmin();
        invite();
        $this->path = invitationApiPath();
        auth()->logout();
        nextRequest();
    });

    it('needs them signed in as themselves', function () {
        // Arrange: nobody signed in

        // Act
        $response = $this->putJson($this->path, ['password' => 'anything', 'password_confirmation' => 'anything']);

        // Assert
        $response->assertForbidden();
        expect(membershipOf($this->existing->id)->status)->toBe('invited');
    });

    it('is their own step once signed in', function () {
        // Arrange
        $this->actingAs($this->existing);

        // Act
        $this->putJson($this->path)->assertNoContent();

        // Assert
        expect(membershipOf($this->existing->id)->status)->toBe('active');
    });
});

describe('a new link', function () {
    it('is sent for an open invitation', function () {
        // Arrange
        asInvitingAdmin();
        invite();
        $membershipId = membershipOf(invitedUserId())->id;
        useAppRole();

        // Act
        $this->postJson("/api/v1/tenancy/memberships/{$membershipId}/invitation")->assertNoContent();

        // Assert
        Notification::assertSentTimes(MembershipInvitation::class, 2);
    });

    it('is not sent for an active member', function () {
        // Arrange
        $memberId = TestRecords::membership($this->organizationId, User::factory()->create()->id);
        asInvitingAdmin();

        // Act
        $response = $this->postJson("/api/v1/tenancy/memberships/{$memberId}/invitation");

        // Assert
        $response->assertNotFound();
    });
});
