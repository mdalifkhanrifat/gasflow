<?php

/**
 * Writing building subscriptions (platform.subscription.manage, D75, D77):
 * subscribe a building (trial or one active period on the building's
 * calendar), move the status by hand, end with the period, change the plan
 * (cancel + new in one transaction). Refused to everyone else; the database
 * rules of V7.37/V7.40 stay the second layer.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

dataset('subscription write layers', [
    'under row-level security' => [true],
    'by the application alone' => [false],
]);

beforeEach(function () {
    $this->freezeSecond();
});

/**
 * A new platform user with the given platform role and the two-factor it may require.
 */
function subscriptionWriter(string $role = 'platform.super_admin'): User
{
    $user = User::factory()->withTwoFactor()->create();
    DB::table('platform_user_roles')->insert(['user_id' => $user->id, 'role_id' => TestRecords::roleId($role)]);

    return $user;
}

/**
 * Signs the user in (in the organization's context when given) and, under
 * row-level security, ends the arrange as the runtime role.
 */
function writeSubscriptionsAs(User $user, bool $rowLevelSecurity = true, ?int $organizationId = null): void
{
    test()->actingAs($user);
    if ($organizationId !== null) {
        test()->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
    }
    if ($rowLevelSecurity) {
        useAppRole();
    }
}

function subscriptionBuildingPublicIdOf(int $buildingId): string
{
    return (string) DB::table('buildings')->where('id', $buildingId)->value('public_id');
}

/**
 * @return array<string, mixed> the subscription row as the owner role sees it
 */
function subscriptionRow(int $id): array
{
    DB::statement('RESET ROLE');

    return (array) DB::table('building_subscriptions')->where('id', $id)->first();
}

describe('subscribing a building', function () {
    it('starts a trial for the version\'s trial days', function (bool $rowLevelSecurity) {
        // Arrange
        $buildingId = TestRecords::building();
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 14]);
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        writeSubscriptionsAs(subscriptionWriter(), $rowLevelSecurity);

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertCreated()
            ->assertJsonPath('data.status', 'trial')
            ->assertJsonPath('data.building.id', $publicId)
            ->assertJsonPath('data.version.id', $versionId)
            ->assertJsonPath('data.current_period_end', null);
        expect(Carbon::parse($response->json('data.trial_ends_at'))->equalTo(now()->addDays(14)))->toBeTrue();
    })->with('subscription write layers');

    it('starts one active period instead when the trial is skipped', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 14]);
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId, 'skip_trial' => true]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.trial_ends_at', null);
        expect(Carbon::parse($response->json('data.current_period_start'))->equalTo(now()))->toBeTrue()
            ->and(Carbon::parse($response->json('data.current_period_end'))->equalTo(now()->setTimezone('Asia/Dhaka')->addMonthNoOverflow()))->toBeTrue();
    });

    it('starts a yearly version without trial days active for a year', function () {
        // Arrange
        $buildingId = TestRecords::building();
        $versionId = TestRecords::activePlanVersion(overrides: ['billing_interval' => 'yearly']);
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'active');
        expect(Carbon::parse($response->json('data.current_period_end'))->equalTo(now()->setTimezone('Asia/Dhaka')->addYearNoOverflow()))->toBeTrue();
    });

    it('refuses a building that already runs a subscription', function () {
        // Arrange
        $buildingId = TestRecords::building();
        TestRecords::buildingSubscription(['building_id' => $buildingId]);
        $versionId = TestRecords::activePlanVersion();
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.building.0', __('subscriptions.subscription_running'));
    });

    it('refuses a version not offered today', function (string $case) {
        // Arrange
        $versionId = match ($case) {
            'draft' => TestRecords::planVersion(),
            'not yet started' => TestRecords::activePlanVersion(effectiveFrom: now()->addMonth()->toDateString()),
            'unknown' => 999999,
        };
        $publicId = subscriptionBuildingPublicIdOf(TestRecords::building());
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.plan_version_id.0', __('subscriptions.subscription_version_not_offered'));
    })->with(['draft', 'not yet started', 'unknown']);

    it('refuses a building of an organization that is not working', function () {
        // Arrange
        $publicId = subscriptionBuildingPublicIdOf(TestRecords::building(TestRecords::organization(['status' => 'pending'])));
        $versionId = TestRecords::activePlanVersion();
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.building.0', __('subscriptions.subscription_organization_not_working'));
    });

    it('refuses a deleted building', function () {
        // Arrange
        $buildingId = TestRecords::building();
        DB::table('buildings')->where('id', $buildingId)->delete();
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        $versionId = TestRecords::activePlanVersion();
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.building.0', __('subscriptions.subscription_building_deleted'));
    });

    it('answers an unknown building as a field error', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion();
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => '01unknown00000000000000000', 'plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.building.0', __('subscriptions.subscription_building_unknown'));
    });

    it('is refused to an organization admin, even for its own building', function (bool $rowLevelSecurity) {
        // Arrange
        $organizationId = TestRecords::organization();
        $buildingId = TestRecords::building($organizationId);
        $publicId = subscriptionBuildingPublicIdOf($buildingId);
        $versionId = TestRecords::activePlanVersion();
        $admin = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $admin->id), 'organization.admin');
        writeSubscriptionsAs($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertForbidden();
        expect(DB::table('building_subscriptions')->where('building_id', $buildingId)->exists())->toBeFalse();
    })->with('subscription write layers');

    it('is refused to a platform user without platform.subscription.manage', function () {
        // Arrange
        $publicId = subscriptionBuildingPublicIdOf(TestRecords::building());
        $versionId = TestRecords::activePlanVersion();
        writeSubscriptionsAs(subscriptionWriter('platform.test_role'));

        // Act
        $response = test()->postJson('/api/v1/platform/subscriptions', ['building' => $publicId, 'plan_version_id' => $versionId]);

        // Assert
        $response->assertForbidden();
    });
});

describe('moving the status by hand', function () {
    it('starts the first period when a trial becomes active', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['starts_at' => now()->subDays(3)]);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active');
        expect(Carbon::parse($response->json('data.current_period_start'))->equalTo(now()))->toBeTrue()
            ->and(Carbon::parse($response->json('data.current_period_end'))->equalTo(now()->setTimezone('Asia/Dhaka')->addMonthNoOverflow()))->toBeTrue();
    });

    it('takes a grace end into grace', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'past_due']);
        $graceEnd = now()->addDays(7);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => 'grace', 'grace_ends_at' => $graceEnd->toIso8601String()]);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'grace');
        expect(Carbon::parse($response->json('data.grace_ends_at'))->equalTo($graceEnd))->toBeTrue();
    });

    it('needs a grace end in the future', function (?string $graceEnd) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'past_due']);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => 'grace', 'grace_ends_at' => $graceEnd]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('grace_ends_at');
    })->with(['missing' => [null], 'past' => ['2020-01-01T00:00:00+06:00']]);

    it('drops the grace end when back to active', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'grace']);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.grace_ends_at', null);
    });

    it('cancels with the times the database stamps', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'active']);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => 'cancelled']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.is_running', false);
        expect($response->json('data.cancelled_at'))->not->toBeNull()->and($response->json('data.ended_at'))->not->toBeNull();
    });

    it('refuses a move the transitions do not allow', function (string $from, string $to) {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => $from]);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/status", ['status' => $to]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.status.0', __('subscriptions.subscription_status_not_allowed'));
        expect(subscriptionRow($id)['status'])->toBe($from);
    })->with([
        'trial to past due' => ['trial', 'past_due'],
        'cancelled to active' => ['cancelled', 'active'],
        'expired to cancelled' => ['expired', 'cancelled'],
    ]);

    it('answers an unknown subscription as not found', function () {
        // Arrange
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson('/api/v1/platform/subscriptions/999999/status', ['status' => 'active']);

        // Assert
        $response->assertNotFound();
    });
});

describe('ending with the period', function () {
    it('marks a running subscription to end with its period, and back', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'active']);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $on = test()->putJson("/api/v1/platform/subscriptions/{$id}/renewal", ['cancel_at_period_end' => true]);
        $off = test()->putJson("/api/v1/platform/subscriptions/{$id}/renewal", ['cancel_at_period_end' => false]);

        // Assert
        $on->assertOk()->assertJsonPath('data.cancel_at_period_end', true);
        $off->assertOk()->assertJsonPath('data.cancel_at_period_end', false);
    });

    it('refuses an ended subscription', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'cancelled']);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->putJson("/api/v1/platform/subscriptions/{$id}/renewal", ['cancel_at_period_end' => true]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.status.0', __('subscriptions.subscription_ended'));
    });
});

describe('changing the plan', function () {
    it('cancels the running subscription and starts the new version active now', function (bool $rowLevelSecurity) {
        // Arrange
        $buildingId = TestRecords::building();
        $oldId = TestRecords::buildingSubscription(['building_id' => $buildingId, 'starts_at' => now()->subDays(5)]);
        $versionId = TestRecords::activePlanVersion(overrides: ['trial_days' => 30]);
        writeSubscriptionsAs(subscriptionWriter(), $rowLevelSecurity);

        // Act
        $response = test()->postJson("/api/v1/platform/subscriptions/{$oldId}/plan-change", ['plan_version_id' => $versionId]);

        // Assert
        $response->assertCreated()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.version.id', $versionId)
            ->assertJsonPath('data.trial_ends_at', null);
        expect($response->json('data.id'))->not->toBe($oldId)
            ->and(subscriptionRow($oldId)['status'])->toBe('cancelled')
            ->and(DB::table('building_subscriptions')->where('building_id', $buildingId)->where('is_active', true)->count())->toBe(1);
    })->with('subscription write layers');

    it('refuses the version it already runs on', function () {
        // Arrange
        $versionId = TestRecords::activePlanVersion();
        $id = TestRecords::buildingSubscription(['plan_version_id' => $versionId]);
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/subscriptions/{$id}/plan-change", ['plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.plan_version_id.0', __('subscriptions.subscription_same_version'));
    });

    it('keeps the running subscription when the new version is not offered', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'active']);
        $draftId = TestRecords::planVersion();
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/subscriptions/{$id}/plan-change", ['plan_version_id' => $draftId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.plan_version_id.0', __('subscriptions.subscription_version_not_offered'));
        expect(subscriptionRow($id)['status'])->toBe('active');
    });

    it('refuses an ended subscription', function () {
        // Arrange
        $id = TestRecords::buildingSubscription(['status' => 'expired']);
        $versionId = TestRecords::activePlanVersion();
        writeSubscriptionsAs(subscriptionWriter());

        // Act
        $response = test()->postJson("/api/v1/platform/subscriptions/{$id}/plan-change", ['plan_version_id' => $versionId]);

        // Assert
        $response->assertUnprocessable()->assertJsonPath('errors.status.0', __('subscriptions.subscription_ended'));
    });
});
