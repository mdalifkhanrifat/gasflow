<?php

/**
 * Writing, starting, stopping, cancelling and reading installation agreements,
 * and waiving their parts (Phase 8E-2, V7.68 and V7.69).
 */

use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->flat = $this->world->flat('A-1');
    $this->terms = fn (array $with = []): array => ['flat_id' => $this->flat['flat'], 'agreement_no' => 'IA-1', 'description' => 'Gas line',
        'principal_amount' => 1000, 'installment_count' => 3, 'start_date' => '2026-09-10', ...$with];
    $this->url = "{$this->world->url}/installation-agreements";
    // Drafted by the signed-in user and moved on, each step with a reason; gives its path.
    $this->agreement = function (array $steps = ['active'], array $with = []): string {
        $path = "{$this->url}/".$this->postJson($this->url, ($this->terms)($with))->assertCreated()->json('data.id');
        foreach ($steps as $status) {
            $this->putJson("{$path}/status", ['status' => $status, 'reason' => 'Agreed'])->assertOk();
        }

        return $path;
    };
});

dataset('agreement layers', ['under row-level security' => [true], 'by the application alone' => [false]]);

describe('a draft', function () {
    it('is for who lives in the flat on the first due day', function (bool $rowLevelSecurity) {
        // Arrange
        $user = $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = $this->postJson($this->url, ($this->terms)());

        // Assert
        $response->assertCreated()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.customer', 'Occupant of A-1')
            ->assertJsonPath('data.flat.code', 'A-1')->assertJsonPath('data.principal_amount', '1000.00')->assertJsonPath('data.start_date', '2026-09-10')
            ->assertJsonPath('data.created_by.id', $user->public_id)->assertJsonPath('data.approved_by', null);
    })->with('agreement layers');

    it('is changed', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);
        $path = ($this->agreement)([]);

        // Act
        $response = $this->putJson($path, ($this->terms)(['installment_count' => 2, 'description' => 'Gas line and meter']));

        // Assert
        $response->assertOk()->assertJsonPath('data.installment_count', 2)->assertJsonPath('data.description', 'Gas line and meter');
    });

    it('is refused with the field that is wrong', function (array $with, string $field, string $message) {
        // Arrange
        $this->world->flat('A-2', false);
        $empty = DB::table('flats')->where('code', 'A-2')->value('id');
        $this->world->signIn('building.manager', $this->world->vendorId);
        ($this->agreement)([], ['agreement_no' => 'IA-9']);

        // Act
        $response = $this->postJson($this->url, ($this->terms)($with === ['empty flat'] ? ['flat_id' => $empty] : $with));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors([$field => __("billing.{$message}")]);
    })->with([
        'an empty flat' => [['empty flat'], 'flat_id', 'nobody_lives_there'],
        'before anyone lived there' => [['start_date' => '2026-01-10'], 'flat_id', 'nobody_lives_there'],
        'a number in use' => [['agreement_no' => 'IA-9'], 'agreement_no', 'agreement_no_taken'],
    ]);

    it('has sensible terms', function (array $with, string $field) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->postJson($this->url, ($this->terms)($with));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors([$field]);
    })->with([
        'a flat of nowhere' => [['flat_id' => 999999999], 'flat_id'],
        'parts of less than 0.01' => [['principal_amount' => 0.5, 'installment_count' => 60], 'principal_amount'],
        'no parts' => [['installment_count' => 0], 'installment_count'],
        'more than ten years' => [['installment_count' => 121], 'installment_count'],
    ]);

    it('is not written by a vendor that stopped supplying', function (bool $rowLevelSecurity) {
        // Arrange
        DB::table('building_vendor_assignments')->where('id', $this->world->assignmentId)->update(['valid_to' => now()->subDay()->toDateString()]);
        $this->world->signIn('building.manager', $this->world->vendorId, $rowLevelSecurity);

        // Act
        $response = $this->postJson($this->url, ($this->terms)());

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['flat_id' => __('billing.not_supplying')]);
    })->with('agreement layers');

    it('is not written by others', function (string $role, string $side) {
        // Arrange
        $this->world->signIn($role, $side === 'owner' ? $this->world->ownerId : $this->world->vendorId, false);

        // Act
        $response = $this->postJson($this->url, ($this->terms)());

        // Assert
        $response->assertNotFound();
    })->with([
        'vendor staff' => ['organization.vendor_staff', 'vendor'],
        'the building\'s admin' => ['organization.admin', 'owner'],
    ]);
});

describe('starting', function () {
    it('makes the parts and keeps who approved it', function (bool $rowLevelSecurity) {
        // Arrange
        $admin = $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);
        $path = ($this->agreement)([]);

        // Act
        $response = $this->putJson("{$path}/status", ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.approved_by.id', $admin->public_id)
            ->assertJsonPath('data.scheduled_amount', '1000.00')->assertJsonPath('data.installments.*.amount', ['333.33', '333.33', '333.34'])
            ->assertJsonPath('data.installments.*.due_on', ['2026-09-10', '2026-10-10', '2026-11-10']);
    })->with('agreement layers');

    it('is the admin\'s step', function (string $status) {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);
        $path = ($this->agreement)([]);

        // Act
        $response = $this->putJson("{$path}/status", ['status' => $status, 'reason' => 'Agreed']);

        // Assert
        $response->assertForbidden();
    })->with(['active', 'cancelled']);

    it('is refused once the customer has left', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)([]);
        DB::statement('RESET ROLE');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        DB::table('meter_occupancy_assignments')->where('id', $this->flat['handover'])->update(['valid_to' => '2026-05-31', 'closing_reading' => 0]);
        DB::table('flat_occupancies')->where('flat_id', $this->flat['flat'])->update(['valid_to' => '2026-05-31']);
        $this->world->signIn('organization.admin', $this->world->vendorId);

        // Act
        $response = $this->putJson("{$path}/status", ['status' => 'active']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status' => __('billing.customer_left')]);
    });

    it('fixes the terms', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)();

        // Act
        $response = $this->putJson($path, ($this->terms)(['principal_amount' => 900]));

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['agreement' => __('billing.agreement_fixed')]);
    });
});

describe('an active agreement', function () {
    it('is stopped and started again with a reason', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)(['active', 'defaulted']);

        // Act
        $response = $this->putJson("{$path}/status", ['status' => 'active', 'reason' => 'Pays again']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonCount(3, 'data.installments');
    });

    it('is cancelled with what was not billed yet', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);
        $path = ($this->agreement)();

        // Act
        $response = $this->putJson("{$path}/status", ['status' => 'cancelled', 'reason' => 'Line removed']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.waived_amount', '1000.00')
            ->assertJsonPath('data.installments.*.status', ['waived', 'waived', 'waived']);
    })->with('agreement layers');

    it('needs a reason to be stopped or cancelled', function (string $status) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)();

        // Act
        $response = $this->putJson("{$path}/status", ['status' => $status]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['reason' => __('billing.reason_needed')]);
    })->with(['defaulted', 'cancelled']);

    it('has one part waived by the admin', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId, $rowLevelSecurity);
        $path = ($this->agreement)();
        $partId = $this->getJson($path)->json('data.installments.1.id');

        // Act
        $response = $this->putJson("{$path}/installments/{$partId}/status", ['status' => 'waived', 'reason' => 'Goodwill']);

        // Assert
        $response->assertNoContent();
        $this->getJson($path)->assertJsonPath('data.installments.*.status', ['scheduled', 'waived', 'scheduled'])->assertJsonPath('data.waived_amount', '333.33');
    })->with('agreement layers');

    it('has no part waived by a manager', function () {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)();
        $partId = $this->getJson($path)->json('data.installments.0.id');
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->putJson("{$path}/installments/{$partId}/status", ['status' => 'waived', 'reason' => 'Goodwill']);

        // Assert
        $response->assertForbidden();
    });
});

describe('the list', function () {
    it('is read by the vendor and the owner, not by another vendor', function (string $role, string $organization, int $rows, bool $manages, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        ($this->agreement)();
        DB::statement('RESET ROLE');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        $organizationId = ['owner' => $this->world->ownerId, 'vendor' => $this->world->vendorId][$organization] ?? TestRecords::organization();
        if ($organization === 'other vendor') {
            TestRecords::accessGrant($this->world->buildingId, $organizationId, ['access_role' => 'gas_vendor']);
            TestRecords::vendorAssignment($this->world->buildingId, '2025-01-01', ['vendor_organization_id' => $organizationId, 'valid_to' => '2025-12-31', 'status' => 'ended']);
        }
        $this->world->signIn($role, $organizationId, $rowLevelSecurity);

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonCount($rows, 'data')->assertJsonPath('meta.manages', $manages);
    })->with([
        'vendor admin' => ['organization.admin', 'vendor', 1, true],
        'vendor staff' => ['organization.vendor_staff', 'vendor', 1, false],
        'owner' => ['organization.admin', 'owner', 1, false],
        'other vendor' => ['organization.admin', 'other vendor', 0, true],
    ])->with('agreement layers');

    it('names the vendor to the owner', function (bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        ($this->agreement)();
        DB::statement('RESET ROLE');
        $name = DB::table('organizations')->where('id', $this->world->vendorId)->value('name');
        $this->world->signIn('organization.admin', $this->world->ownerId, $rowLevelSecurity);

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('data.0.vendor', $name);
    })->with('agreement layers');

    it('finds one by its customer', function (string $search, int $rows) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        ($this->agreement)();

        // Act
        $response = $this->getJson("{$this->url}?search={$search}");

        // Assert
        $response->assertOk()->assertJsonCount($rows, 'data');
    })->with([['Occupant', 1], ['Nobody', 0]]);

    it('tells managers from those who decide', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertOk()->assertJsonPath('meta', fn (array $meta): bool => $meta['manages'] === true && $meta['decides'] === false);
    });

    it('hides one of another vendor of the building', function (string $method, string $under, array $body, bool $rowLevelSecurity) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)();
        $partId = $this->getJson($path)->json('data.installments.0.id');
        DB::statement('RESET ROLE');
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        $otherId = TestRecords::organization();
        TestRecords::accessGrant($this->world->buildingId, $otherId, ['access_role' => 'gas_vendor']);
        TestRecords::vendorAssignment($this->world->buildingId, '2025-01-01', ['vendor_organization_id' => $otherId, 'valid_to' => '2025-12-31', 'status' => 'ended']);
        $this->world->signIn('organization.admin', $otherId, $rowLevelSecurity);

        // Act
        $response = $this->json($method, $path.str_replace('{part}', (string) $partId, $under), $body === ['terms'] ? ($this->terms)() : $body);

        // Assert
        $response->assertNotFound();
    })->with([
        'reading it' => ['GET', '', []],
        'its terms' => ['PUT', '', ['terms']],
        'its status' => ['PUT', '/status', ['status' => 'cancelled', 'reason' => 'Mine now']],
        'its part' => ['PUT', '/installments/{part}/status', ['status' => 'waived', 'reason' => 'Mine now']],
    ])->with('agreement layers');

    it('is not changed by the building\'s admin', function (string $under, array $change) {
        // Arrange
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $path = ($this->agreement)([]);
        $this->world->signIn('organization.admin', $this->world->ownerId, false);

        // Act
        $response = $this->putJson($path.$under, ($this->terms)($change));

        // Assert
        $response->assertNotFound();
        expect(DB::table('installation_agreements')->value('status'))->toBe('draft');
    })->with([
        'its terms' => ['', ['principal_amount' => 900]],
        'its status' => ['/status', ['status' => 'active']],
    ]);
});

describe('the customer\'s name', function () {
    it('is the database\'s own, whatever is written', function () {
        // Arrange
        $customerId = DB::table('flat_occupancies')->where('flat_id', $this->flat['flat'])->value('customer_id');

        // Act
        $id = TestRecords::installationAgreement($this->world->buildingId, ['flat_id' => $this->flat['flat'], 'customer_id' => $customerId,
            'start_date' => '2026-09-10', 'customer_name_snapshot' => 'Somebody else']);

        // Assert
        expect(DB::table('installation_agreements')->where('id', $id)->value('customer_name_snapshot'))->toBe('Occupant of A-1');
    });
});
