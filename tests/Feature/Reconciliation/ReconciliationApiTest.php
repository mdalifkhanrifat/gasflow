<?php

/**
 * The reconciliation of a reading period (D80-7G, V7.58): what the main
 * meter measured against the others, made once the period is approved and
 * decided by how far they differ. Read with reconciliation.view, written
 * with reconciliation.review. Under row-level security and by the
 * application alone.
 */

use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId);
    $this->mainId = placedMainMeter($this->buildingId, 'MAIN-1');
    $this->reconciled = function (float $submeters, int $month = 10): string {
        [$periodId] = TestRecords::reconcilablePeriod($this->buildingId, $month, $this->mainId, 100, $submeters);

        return reconciliationUrl($this->buildingId, $periodId);
    };
});

dataset('reconciliation layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

function placedMainMeter(int $buildingId, string $number): int
{
    $meterId = TestRecords::meter($buildingId, ['meter_number' => $number, 'meter_type' => 'main']);
    TestRecords::meterAssignment($meterId, null, '2026-01-01');

    return $meterId;
}

function reconciliationUrl(int $buildingId, int $periodId): string
{
    return '/api/v1/buildings/'.DB::table('buildings')->where('id', $buildingId)->value('public_id')."/reading-periods/{$periodId}/reconciliation";
}

/**
 * Signs in a new member of the organization with an organization role, or a
 * building role in the given building.
 */
function reconcileAs(string $role, int $organizationId, ?int $buildingId = null, bool $rowLevelSecurity = true): User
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

    return $user;
}

describe('the balance of a period', function () {
    it('compares the main meter with the others', function (bool $rowLevelSecurity) {
        // Arrange
        $url = ($this->reconciled)(96);
        reconcileAs('organization.vendor_staff', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $response = test()->getJson($url);

        // Assert
        $response->assertOk()->assertJson([
            'data' => [
                'blocker' => null, 'main_meter' => ['id' => $this->mainId, 'meter_number' => 'MAIN-1'],
                'main_consumption' => '100.000000', 'submeter_total' => '96.000000', 'variance' => '4.000000',
                'variance_percent' => '4.00', 'tolerance_percent' => 5, 'within_tolerance' => true,
                'reconciliation' => null, 'rejected' => [], 'missing' => ['total' => 0], 'ended' => ['total' => 0],
            ],
            'meta' => ['manages' => false],
        ]);
    })->with('reconciliation layers');

    it('is within the tolerance up to 5% either way', function (float $submeters, bool $within) {
        // Arrange
        $url = ($this->reconciled)($submeters);
        reconcileAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson($url);

        // Assert
        $response->assertJsonPath('data.within_tolerance', $within)->assertJsonPath('meta.manages', true);
    })->with(['5% less' => [95, true], '5% more' => [105, true], 'just above, less' => [94.999, false], 'just above, more' => [105.001, false]]);

    it('names the meters whose use it lacks', function () {
        // Arrange
        $url = ($this->reconciled)(96);
        $unreadId = TestRecords::meter($this->buildingId, ['meter_number' => 'UNREAD']);
        TestRecords::meterAssignment($unreadId, TestRecords::flat($this->buildingId, ['code' => 'A-1']), '2026-01-01');
        $takenOutId = TestRecords::meter($this->buildingId, ['meter_number' => 'OUT']);
        TestRecords::meterAssignment($takenOutId, TestRecords::flat($this->buildingId, ['code' => 'A-2']), '2026-01-01', ['valid_to' => '2026-10-12']);
        reconcileAs('organization.admin', $this->organizationId);

        // Act
        $response = test()->getJson($url);

        // Assert
        $response->assertJsonPath('data.missing', ['total' => 1, 'meters' => [['meter_number' => 'UNREAD', 'flat' => 'A-1']]])
            ->assertJsonPath('data.ended', ['total' => 1, 'meters' => [['meter_number' => 'OUT', 'flat' => 'A-2', 'last_day' => '2026-10-12']]]);
    });
});

describe('a period that cannot be reconciled', function () {
    it('says why, in the balance and when it is tried', function (string $blocker, Closure $arrange) {
        // Arrange
        $url = reconciliationUrl($this->buildingId, $arrange->call($this));
        reconcileAs('organization.admin', $this->organizationId);

        // Act
        $shown = test()->getJson($url);
        $tried = test()->postJson($url);

        // Assert
        $shown->assertOk()->assertJsonPath('data.blocker', $blocker)->assertJsonPath('data.variance', null);
        $tried->assertUnprocessable()->assertJsonValidationErrors(['reconciliation' => __("metering.reconciliation_{$blocker}")]);
    })->with([
        'not approved yet' => ['period_not_approved', fn () => TestRecords::readingPeriod($this->buildingId, 10)],
        'without a main meter' => ['no_main_meter', function () {
            DB::table('meter_assignments')->where('meter_id', $this->mainId)->update(['valid_to' => '2026-10-15', 'closing_reading' => 5]);

            return TestRecords::approvedReadingPeriod($this->buildingId, 10);
        }],
        'with two of them' => ['several_main_meters', function () {
            placedMainMeter($this->buildingId, 'MAIN-2');

            return TestRecords::reconcilablePeriod($this->buildingId, 10, $this->mainId)[0];
        }],
        'without a reading of it' => ['main_not_read', fn () => TestRecords::approvedReadingPeriod($this->buildingId, 10)],
    ]);
});

describe('making a reconciliation', function () {
    it('keeps the balance to be decided on', function (string $role, bool $rowLevelSecurity) {
        // Arrange
        $url = ($this->reconciled)(96);
        reconcileAs($role, $this->organizationId, $role === 'building.manager' ? $this->buildingId : null, $rowLevelSecurity);

        // Act
        $response = test()->postJson($url);

        // Assert
        $response->assertCreated()->assertJsonPath('data.reconciliation.status', 'pending_review')
            ->assertJsonPath('data.reconciliation.decided_at', null)->assertJsonPath('data.variance', '4.000000');
    })->with(['organization.admin', 'building.manager'])->with('reconciliation layers');

    it('happens once', function () {
        // Arrange
        $url = ($this->reconciled)(96);
        reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($url)->assertCreated();

        // Act
        $response = test()->postJson($url);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reconciliation' => __('metering.reconciliation_exists')]);
    });

    it('happens again after a rejection, which stays readable', function () {
        // Arrange
        $url = ($this->reconciled)(96);
        $admin = reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($url)->assertCreated();
        test()->putJson("{$url}/decision", ['decision' => 'rejected', 'note' => 'Check the riser'])->assertOk()->assertJsonPath('data.reconciliation', null);

        // Act
        $response = test()->postJson($url);

        // Assert
        $response->assertCreated()->assertJsonPath('data.reconciliation.status', 'pending_review')->assertJsonCount(1, 'data.rejected')
            ->assertJson(['data' => ['rejected' => [['note' => 'Check the riser', 'decided_by' => ['id' => $admin->public_id]]]]]);
    });
});

describe('deciding on a reconciliation', function () {
    it('follows the variance', function (float $submeters, string $decision, bool $rowLevelSecurity) {
        // Arrange
        $url = ($this->reconciled)($submeters);
        $admin = reconcileAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);
        test()->postJson($url)->assertCreated();

        // Act
        $response = test()->putJson("{$url}/decision", ['decision' => $decision, 'note' => 'Leak at the riser']);

        // Assert
        $response->assertOk()->assertJson(['data' => ['reconciliation' => ['status' => $decision, 'note' => 'Leak at the riser', 'decided_by' => ['id' => $admin->public_id]]]]);
        expect($response->json('data.reconciliation.decided_at'))->not->toBeNull();
    })->with(['accepted within' => [96, 'accepted'], 'adjusted above' => [80, 'adjusted']])->with('reconciliation layers');

    it('refuses the decision for the other case', function (float $submeters, string $decision, string $message) {
        // Arrange
        $url = ($this->reconciled)($submeters);
        reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($url)->assertCreated();

        // Act
        $response = test()->putJson("{$url}/decision", ['decision' => $decision, 'note' => 'Anyway']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['decision' => __($message, ['percent' => 5])]);
    })->with([
        'accepted above' => [80, 'accepted', 'metering.reconciliation_above'],
        'adjusted within' => [96, 'adjusted', 'metering.reconciliation_within'],
    ]);

    it('needs a note unless it is accepted', function (string $decision) {
        // Arrange
        $url = ($this->reconciled)(80);
        reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($url)->assertCreated();

        // Act
        $response = test()->putJson("{$url}/decision", ['decision' => $decision]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors('note');
    })->with(['adjusted', 'rejected']);

    it('happens once', function () {
        // Arrange
        $url = ($this->reconciled)(96);
        reconcileAs('organization.admin', $this->organizationId);
        test()->postJson($url)->assertCreated();
        test()->putJson("{$url}/decision", ['decision' => 'accepted'])->assertOk();

        // Act
        $response = test()->putJson("{$url}/decision", ['decision' => 'rejected', 'note' => 'Too late']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['decision' => __('metering.reconciliation_not_waiting')]);
    });
});

describe('who works on reconciliations', function () {
    it('leaves the others out', function (string $role, int $read, bool $rowLevelSecurity) {
        // Arrange
        $url = ($this->reconciled)(96);
        reconcileAs($role, $this->organizationId, str_starts_with($role, 'building.') ? $this->buildingId : null, $rowLevelSecurity);

        // Act
        $answers = [test()->getJson($url)->status(), test()->postJson($url)->status(), test()->putJson("{$url}/decision", ['decision' => 'accepted'])->status()];

        // Assert
        expect($answers)->toBe([$read, 404, 404]);
    })->with(['vendor staff read' => ['organization.vendor_staff', 200], 'caretakers do not' => ['building.caretaker', 404]])->with('reconciliation layers');

    it('lets a grantee write only as a building manager', function (string $accessRole, int $written) {
        // Arrange
        $url = ($this->reconciled)(96);
        $granteeId = TestRecords::organization();
        TestRecords::accessGrant($this->buildingId, $granteeId, ['access_role' => $accessRole]);
        reconcileAs('organization.admin', $granteeId);

        // Act
        $answers = [test()->getJson($url)->status(), test()->postJson($url)->status()];

        // Assert
        expect($answers)->toBe([200, $written]);
    })->with(['building manager' => ['building_manager', 201], 'gas vendor' => ['gas_vendor', 404]]);

    it('does not find the period of another building', function (bool $rowLevelSecurity) {
        // Arrange
        [$periodId] = TestRecords::reconcilablePeriod(TestRecords::building(TestRecords::organization()));
        $url = reconciliationUrl($this->buildingId, $periodId);
        reconcileAs('organization.admin', $this->organizationId, rowLevelSecurity: $rowLevelSecurity);

        // Act
        $answers = [test()->getJson($url)->status(), test()->postJson($url)->status(), test()->putJson("{$url}/decision", ['decision' => 'accepted'])->status()];

        // Assert
        expect($answers)->toBe([404, 404, 404]);
    })->with('reconciliation layers');
});
