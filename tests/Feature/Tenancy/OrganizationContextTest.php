<?php

/**
 * Each request of a signed-in user works in one organization (design 01
 * §12.4): resolved from the user's active memberships, never from an id the
 * client sends, kept as a choice in the server session and checked again on
 * every request; app.organization_id follows it, and so does the access session.
 */

use App\Models\Organizations\Organization;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\TestRecords;

beforeEach(function () {
    Route::middleware('web')->get('/_test/tenant', fn () => [
        'organization_id' => (string) DB::scalar("select current_setting('app.organization_id', true)"),
    ]);
});

/**
 * A new user with an active membership of each given organization.
 */
function tenancyMember(int ...$organizationIds): User
{
    $user = User::factory()->create();
    foreach ($organizationIds as $organizationId) {
        TestRecords::membership($organizationId, $user->id);
    }

    return $user;
}

function publicIdOf(string $table, int $id): string
{
    return (string) DB::table($table)->where('id', $id)->value('public_id');
}

/**
 * The state a new request starts with in production: the test keeps one
 * application and one database transaction for all its requests.
 */
function nextTenancyRequest(): void
{
    app()->forgetScopedInstances();
    setDatabaseContext(['user_id' => '', 'organization_id' => '', 'session_id' => '']);
}

/**
 * The organization of the current request as PostgreSQL sees it.
 */
function postgresOrganizationOf(User $user): string
{
    return (string) test()->actingAs($user)->getJson('/_test/tenant')->json('organization_id');
}

describe('resolving the organization', function () {
    it('works in the only organization of a member without a choice', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        $publicId = publicIdOf('organizations', $organizationId);
        useAppRole();

        // Act
        $response = $this->actingAs($user)->getJson('/api/v1/tenancy/context');

        // Assert
        $response->assertOk()->assertJsonPath('data.organization.id', $publicId);
    });

    it('sets the organization for row-level security', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe((string) $organizationId);
    });

    it('works in no organization while a member of several has not chosen', function () {
        // Arrange
        $user = tenancyMember(TestRecords::organization(), TestRecords::organization());
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe('');
    });

    it('works in the chosen organization', function () {
        // Arrange
        $chosenId = TestRecords::organization();
        $user = tenancyMember(TestRecords::organization(), $chosenId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $chosenId, 'building_id' => null]]);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe((string) $chosenId);
    });

    it('ignores a choice of an organization the user is not a member of', function () {
        // Arrange
        $ownId = TestRecords::organization();
        $user = tenancyMember($ownId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => TestRecords::organization(), 'building_id' => null]]);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe((string) $ownId);
    });

    it('drops a choice once the membership is no longer active', function (string $status) {
        // Arrange
        $chosenId = TestRecords::organization();
        $user = tenancyMember($chosenId);
        DB::table('organization_memberships')->where('user_id', $user->id)->update(['status' => $status]);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $chosenId, 'building_id' => null]]);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe('');
    })->with(['invited', 'suspended', 'revoked']);

    it('drops a choice once the membership is switched off', function () {
        // Arrange
        $chosenId = TestRecords::organization();
        $user = tenancyMember($chosenId);
        DB::table('organization_memberships')->where('user_id', $user->id)->update(['is_active' => false]);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $chosenId, 'building_id' => null]]);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe('');
    });

    it('gives no context in an organization that is not available', function (string $status) {
        // Arrange
        $organizationId = TestRecords::organization();
        DB::table('organizations')->where('id', $organizationId)->update(['status' => $status]);
        $user = tenancyMember($organizationId);
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe('');
    })->with(['suspended', 'closed']);

    it('gives no context in a deleted organization', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        DB::table('organizations')->where('id', $organizationId)->delete();
        useAppRole();

        // Act
        $postgres = postgresOrganizationOf($user);

        // Assert
        expect($postgres)->toBe('');
    });

    it('forgets a dropped choice in the session', function () {
        // Arrange
        $user = tenancyMember(TestRecords::organization(), TestRecords::organization());
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => TestRecords::organization(), 'building_id' => null]]);
        useAppRole();

        // Act
        $this->actingAs($user)->getJson('/_test/tenant');

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => null, 'building_id' => null]);
    });

    it('gives a guest no organization', function () {
        // Arrange
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => TestRecords::organization(), 'building_id' => null]]);
        useAppRole();

        // Act
        $response = $this->getJson('/_test/tenant');

        // Assert
        expect($response->json('organization_id'))->toBe('');
    });
});

describe('choosing an organization', function () {
    it('works in it from the next request', function () {
        // Arrange
        $chosenId = TestRecords::organization();
        $user = tenancyMember(TestRecords::organization(), $chosenId);
        $publicId = publicIdOf('organizations', $chosenId);
        useAppRole();

        // Act
        $this->actingAs($user)
            ->putJson('/api/v1/tenancy/organization', ['organization' => $publicId])
            ->assertNoContent();

        // Assert
        nextTenancyRequest();
        expect(postgresOrganizationOf($user))->toBe((string) $chosenId);
    });

    it('refuses an organization the user is not a member of', function () {
        // Arrange
        $user = tenancyMember(TestRecords::organization());
        $publicId = publicIdOf('organizations', TestRecords::organization());
        useAppRole();

        // Act
        $response = $this->actingAs($user)
            ->putJson('/api/v1/tenancy/organization', ['organization' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors(['organization' => 'এই প্রতিষ্ঠানে আপনি কাজ করতে পারবেন না।']);
    });

    it('answers an unknown organization the same way', function () {
        // Arrange
        $user = tenancyMember(TestRecords::organization());
        useAppRole();

        // Act
        $response = $this->actingAs($user)
            ->putJson('/api/v1/tenancy/organization', ['organization' => str_repeat('0', 26)]);

        // Assert
        $response->assertJsonValidationErrors(['organization' => 'এই প্রতিষ্ঠানে আপনি কাজ করতে পারবেন না।']);
    });

    it('refuses an organization whose membership is not active', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        DB::table('organization_memberships')->where('user_id', $user->id)->update(['status' => 'suspended']);
        $publicId = publicIdOf('organizations', $organizationId);
        useAppRole();

        // Act
        $response = $this->actingAs($user)
            ->putJson('/api/v1/tenancy/organization', ['organization' => $publicId]);

        // Assert
        $response->assertJsonValidationErrors('organization');
    });

    it('keeps the earlier choice when refused', function () {
        // Arrange
        $chosenId = TestRecords::organization();
        $user = tenancyMember(TestRecords::organization(), $chosenId);
        $this->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $chosenId, 'building_id' => null]]);
        useAppRole();

        // Act
        $this->actingAs($user)->putJson('/api/v1/tenancy/organization', ['organization' => str_repeat('0', 26)]);

        // Assert
        expect(session(TenantChoice::SESSION_KEY))->toBe(['organization_id' => $chosenId, 'building_id' => null]);
    });

    it('is only for a signed-in user', function () {
        // Arrange
        useAppRole();

        // Act
        $response = $this->putJson('/api/v1/tenancy/organization', ['organization' => str_repeat('0', 26)]);

        // Assert
        $response->assertUnauthorized();
    });
});

describe('the access session', function () {
    it('moves into the organization the user works in', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        $sessionId = TestRecords::accessSession($user->id);
        $this->withSession([TrackedAccessSession::SESSION_KEY => ['id' => $sessionId, 'user_id' => $user->id, 'seen_at' => now()->getTimestamp()]]);
        useAppRole();

        // Act
        $this->actingAs($user)->getJson('/_test/tenant');

        // Assert
        DB::statement('reset role');
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('organization_id'))->toBe($organizationId);
    });

    it('leaves the organization when the user no longer works in one', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId, TestRecords::organization());
        $sessionId = TestRecords::accessSession($user->id, ['organization_id' => $organizationId]);
        $this->withSession([TrackedAccessSession::SESSION_KEY => [
            'id' => $sessionId, 'user_id' => $user->id, 'seen_at' => now()->getTimestamp(), 'organization_id' => $organizationId,
        ]]);
        useAppRole();

        // Act
        $this->actingAs($user)->getJson('/_test/tenant');

        // Assert
        DB::statement('reset role');
        expect(DB::table('access_sessions')->where('id', $sessionId)->value('organization_id'))->toBeNull();
    });

    it('is not written again while the organization stays the same', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        $sessionId = TestRecords::accessSession($user->id, ['organization_id' => $organizationId]);
        $this->withSession([TrackedAccessSession::SESSION_KEY => [
            'id' => $sessionId, 'user_id' => $user->id, 'seen_at' => now()->getTimestamp(), 'organization_id' => $organizationId,
        ]]);
        useAppRole();
        $updates = 0;
        DB::listen(function ($query) use (&$updates) {
            $updates += str_starts_with($query->sql, 'update "access_sessions"') ? 1 : 0;
        });

        // Act
        $this->actingAs($user)->getJson('/_test/tenant');

        // Assert
        expect($updates)->toBe(0);
    });

    it('remembers its organization for the next request', function () {
        // Arrange
        $organizationId = TestRecords::organization();
        $user = tenancyMember($organizationId);
        $sessionId = TestRecords::accessSession($user->id);
        $this->withSession([TrackedAccessSession::SESSION_KEY => ['id' => $sessionId, 'user_id' => $user->id, 'seen_at' => now()->getTimestamp()]]);
        useAppRole();

        // Act
        $this->actingAs($user)->getJson('/_test/tenant');

        // Assert
        expect(session(TrackedAccessSession::SESSION_KEY.'.organization_id'))->toBe($organizationId);
    });
});

describe('organizations a user may work in', function () {
    it('are those of their own active memberships, also past row-level security', function () {
        // Arrange
        $ownId = TestRecords::organization();
        $user = tenancyMember($ownId);
        $otherId = TestRecords::organization();
        tenancyMember($otherId);

        // Act
        $ids = Organization::query()->workableBy($user->id)->pluck('id')->all();

        // Assert
        expect($ids)->toBe([$ownId]);
    });
});
