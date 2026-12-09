<?php

/**
 * The versions of a plan (Phase 5D-1, D75-5): a new price is a new draft
 * version that ends the version it follows the day before, numbered above
 * every version of its interval, with the features of the template or of an
 * earlier version; a draft changes freely and moving its start moves that
 * end; discarding it gives the end back; draft -> active -> retired, with
 * subscribers kept. Only with platform.catalogue.manage. Under row-level
 * security and by the application alone.
 */

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\PlanCatalogueReaders as Readers;
use Tests\Support\TestRecords;

dataset('plan version layers', Readers::LAYERS);

/**
 * @return array<string, mixed> the plan's version of the interval with that number, as the API gives it
 */
function listedVersion(TestResponse $response, int $number, string $interval = 'monthly'): array
{
    $versions = collect($response->json('data.versions'));

    return $versions->first(fn (array $version): bool => $version['version_no'] === $number && $version['billing_interval'] === $interval)
        ?? throw new RuntimeException("No {$interval} version {$number}");
}

/**
 * @param  array<string, mixed>  $version
 * @return array<string, bool> the version's features, enabled by code
 */
function versionFeatures(array $version): array
{
    return array_column($version['features'], 'enabled', 'feature');
}

/**
 * BILLING_ONLY's first monthly version, offered from 2026-01-01 at 1500 BDT with billing.
 */
function offeredBillingOnly(): int
{
    return TestRecords::activePlanVersion(Readers::planId('BILLING_ONLY'), '2026-01-01', ['module.billing'], ['trial_days' => 7]);
}

describe('a new version', function () {
    it('starts as the plan\'s first draft with the default features', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/plans/SUPPLY_BILLING/versions', [
            'billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => '2500.50',
        ]);

        // Assert
        $response->assertCreated();
        $version = listedVersion($response, 1);
        expect($version)->toMatchArray(['status' => 'draft', 'price' => '2500.50', 'currency' => 'BDT', 'trial_days' => 0, 'effective_from' => '2027-01-01', 'effective_to' => null])
            ->and(versionFeatures($version))->toBe(['module.billing' => true, 'module.gas_supply' => true, 'module.system_setup' => false]);
    })->with('plan version layers');

    it('needs a price when there is no earlier version to copy', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans/SUPPLY_BILLING/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['price' => __('subscriptions.version_price_needed')]);
    });

    it('ends the version it follows the day before and copies its terms and features', function (bool $rowLevelSecurity) {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01']);

        // Assert
        $response->assertCreated();
        expect(listedVersion($response, 1))->toMatchArray(['status' => 'active', 'effective_to' => '2026-12-31'])
            ->and(listedVersion($response, 2))->toMatchArray(['status' => 'draft', 'price' => '1500.00', 'trial_days' => 7, 'effective_from' => '2027-01-01'])
            ->and(versionFeatures(listedVersion($response, 2)))->toBe(['module.billing' => true]);
    })->with('plan version layers');

    it('copies the template when asked, with the price given', function () {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', [
            'billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'copy_from' => 'template', 'price' => 900,
        ]);

        // Assert
        expect(versionFeatures(listedVersion($response->assertCreated(), 2)))->toBe(['module.billing' => true, 'module.gas_supply' => false, 'module.system_setup' => false])
            ->and(listedVersion($response, 2)['price'])->toBe('900.00');
    });

    it('keeps the other interval as it is', function () {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'yearly', 'effective_from' => '2027-01-01', 'price' => 15000]);

        // Assert
        expect(listedVersion($response->assertCreated(), 1, 'yearly')['status'])->toBe('draft')
            ->and(listedVersion($response, 1)['effective_to'])->toBeNull();
    });

    it('is numbered above a discarded draft', function (bool $rowLevelSecurity) {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01']), 2);
        $this->deleteJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}")->assertOk();

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-02-01']);

        // Assert
        expect(array_column($response->assertCreated()->json('data.versions'), 'version_no'))->toBe([3, 1]);
    })->with('plan version layers');

    it('starts after the start of the version it follows', function (bool $rowLevelSecurity) {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2026-01-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors([
            'effective_from' => __('subscriptions.version_starts_too_early', ['date' => '2026-01-01']),
        ]);
    })->with('plan version layers');

    it('never ends the version it follows before a subscriber started', function (bool $rowLevelSecurity) {
        // Arrange
        TestRecords::buildingSubscription(['plan_version_id' => offeredBillingOnly(), 'starts_at' => '2026-03-10 09:00:00+06']);
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2026-02-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['lifecycle']);
        expect(listedVersion($this->getJson('/api/v1/plans/BILLING_ONLY'), 1)['effective_to'])->toBeNull();
    })->with('plan version layers');

    it('waits while a draft of the interval is open', function () {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff());
        $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01'])->assertCreated();

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-06-01']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['billing_interval' => __('subscriptions.version_draft_open')]);
    });

    it('is refused on a retired plan', function () {
        // Arrange
        DB::table('saas_plans')->where('code', 'BILLING_ONLY')->update(['status' => 'retired']);
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['plan' => __('subscriptions.plan_retired')]);
    });

    it('copies only a version of the same plan', function () {
        // Arrange
        $otherVersionId = TestRecords::activePlanVersion(Readers::planId('SUPPLY_BILLING'));
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', [
            'billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'copy_from' => (string) $otherVersionId,
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['copy_from' => __('subscriptions.version_unknown')]);
    });

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]);

        // Assert
        $response->assertForbidden();
    })->with('plan version layers');
});

describe('a draft version', function () {
    it('changes its price, trial days and features', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}", [
            'price' => '1200', 'trial_days' => 14, 'currency' => 'USD',
            'features' => [['feature' => 'module.gas_supply', 'enabled' => true], ['feature' => 'reports.advanced', 'enabled' => true]],
        ]);

        // Assert
        $version = listedVersion($response->assertOk(), 1);
        expect($version)->toMatchArray(['price' => '1200.00', 'trial_days' => 14, 'currency' => 'USD'])
            ->and(versionFeatures($version))->toBe([
                'module.billing' => true, 'module.gas_supply' => true, 'module.system_setup' => false, 'reports.advanced' => true,
            ]);
    })->with('plan version layers');

    it('refuses a limit on a feature that has none', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}", [
            'features' => [['feature' => 'module.billing', 'enabled' => true, 'limit' => 10]],
        ]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['features.0.limit' => __('subscriptions.feature_has_no_limit')]);
    });

    it('moves the end of the version it follows with its start', function (bool $rowLevelSecurity) {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01']), 2);

        // Act
        $later = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}", ['effective_from' => '2027-03-01']);
        $earlier = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}", ['effective_from' => '2026-12-15']);

        // Assert
        expect(listedVersion($later->assertOk(), 1)['effective_to'])->toBe('2027-02-28')
            ->and(listedVersion($earlier->assertOk(), 1)['effective_to'])->toBe('2026-12-14')
            ->and(listedVersion($earlier, 2)['effective_from'])->toBe('2026-12-15');
    })->with('plan version layers');

    it('is discarded, and the version it followed runs on', function (bool $rowLevelSecurity) {
        // Arrange
        offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01']), 2);

        // Act
        $response = $this->deleteJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}");

        // Assert
        expect(array_column($response->assertOk()->json('data.versions'), 'version_no'))->toBe([1])
            ->and(listedVersion($response, 1)['effective_to'])->toBeNull();
    })->with('plan version layers');

    it('is not found under another plan', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);

        // Act
        $response = $this->putJson("/api/v1/plans/SUPPLY_BILLING/versions/{$draft['id']}", ['price' => 1]);

        // Assert
        $response->assertNotFound();
    });
});

describe('an offered version', function () {
    it('no longer changes', function (bool $rowLevelSecurity) {
        // Arrange
        $versionId = offeredBillingOnly();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$versionId}", ['price' => 1]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['version' => __('subscriptions.version_not_draft')]);
    })->with('plan version layers');

    it('is not discarded', function () {
        // Arrange
        $versionId = offeredBillingOnly();
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->deleteJson("/api/v1/plans/BILLING_ONLY/versions/{$versionId}");

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['version']);
    });
});

describe('a version\'s status', function () {
    it('offers a draft with a feature on', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}/status", ['status' => 'active']);

        // Assert
        expect(listedVersion($response->assertOk(), 1)['status'])->toBe('active');
    })->with('plan version layers');

    it('needs a feature on', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());
        $draft = listedVersion($this->postJson('/api/v1/plans/BILLING_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);
        $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}", ['features' => [['feature' => 'module.billing', 'enabled' => false]]])->assertOk();

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$draft['id']}/status", ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.version_needs_feature')]);
    });

    it('needs an offered plan', function () {
        // Arrange
        Readers::plan('METER_ONLY');
        Readers::signIn(Readers::platformStaff());
        $draft = listedVersion($this->postJson('/api/v1/plans/METER_ONLY/versions', ['billing_interval' => 'monthly', 'effective_from' => '2027-01-01', 'price' => 900]), 1);

        // Act
        $response = $this->putJson("/api/v1/plans/METER_ONLY/versions/{$draft['id']}/status", ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.plan_not_offered')]);
    });

    it('retires an offered version and its subscribers keep it', function (bool $rowLevelSecurity) {
        // Arrange
        $versionId = offeredBillingOnly();
        TestRecords::buildingSubscription(['plan_version_id' => $versionId]);
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$versionId}/status", ['status' => 'retired']);

        // Assert
        expect(listedVersion($response->assertOk(), 1))->toMatchArray(['status' => 'retired', 'running_subscriptions' => 1]);
    })->with('plan version layers');

    it('never brings a retired version back', function () {
        // Arrange
        $versionId = offeredBillingOnly();
        DB::table('plan_versions')->where('id', $versionId)->update(['status' => 'retired']);
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$versionId}/status", ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('subscriptions.version_status_not_allowed')]);
    });

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        $versionId = offeredBillingOnly();
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->putJson("/api/v1/plans/BILLING_ONLY/versions/{$versionId}/status", ['status' => 'retired']);

        // Assert
        $response->assertForbidden();
    })->with('plan version layers');
});
