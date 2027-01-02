<?php

/**
 * The history page of an organization (Phase 11D). The admin of a gas vendor
 * changes the phone number of a customer, Rahima Begum, today.
 */

use App\Services\Lifecycle\History\OrganizationHistory;
use App\Services\Lifecycle\History\RecordNames;
use Illuminate\Support\Facades\DB;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    $this->world = new BillingWorld;
    $this->world->startBilling();
    $this->customerId = TestRecords::customer($this->world->vendorId, ['full_name' => 'Rahima Begum', 'phone' => '01711000001']);
    $this->admin = $this->world->signIn('organization.admin', $this->world->vendorId);
    // The organization and the person of a request.
    setDatabaseContext(['user_id' => $this->admin->id, 'organization_id' => $this->world->vendorId]);
    DB::table('customers')->where('id', $this->customerId)->update(['phone' => '01711000002']);
    $this->history = fn (array $query = []) => $this->getJson('/api/v1/history?'.http_build_query($query));
});

describe('the history of an organization', function () {
    it('tells what changed in which record, and who did it', function () {
        // Act
        $response = ($this->history)();

        // Assert
        $response->assertOk()->assertJsonPath('data.0.entity', 'customers')->assertJsonPath('data.0.name', 'Rahima Begum')
            ->assertJsonPath('data.0.operation', 'update')->assertJsonPath('data.0.changed_by', $this->admin->name)
            ->assertJsonPath('data.0.changes', [['column' => 'phone', 'old' => '01711000001', 'new' => '01711000002']]);
    });

    it('is refused to a building role', function () {
        // Arrange
        $this->world->signIn('building.manager', $this->world->vendorId);

        // Act
        $response = ($this->history)();

        // Assert
        $response->assertForbidden();
    });

    it('does not hold what another organization did', function () {
        // Arrange
        DB::statement('RESET ROLE');
        $this->world->signIn('organization.admin', TestRecords::organization());

        // Act
        $response = ($this->history)();

        // Assert
        expect(array_intersect($response->assertOk()->json('data.*.name'), ['Rahima Begum']))->toBe([]);
    });

    it('leaves out what the system keeps for itself', function () {
        // Arrange
        $tables = array_merge(...array_values(OrganizationHistory::AREAS));

        // Act
        $entities = ($this->history)()->assertOk()->json('data.*.entity');

        // Assert
        expect(array_diff($entities, $tables))->toBe([]);
    });

    it('leaves out a change with nothing to tell', function () {
        // Arrange
        DB::table('customers')->where('id', $this->customerId)->update(['user_id' => $this->admin->id]);

        // Act
        $response = ($this->history)(['area' => 'customers']);

        // Assert
        $response->assertOk()->assertJsonPath('data.0.changes.0.column', 'phone');
    });

    it('goes on after the last entry of a page', function () {
        // Arrange
        foreach (range(1, 60) as $number) {
            DB::table('customers')->where('id', $this->customerId)->update(['address' => "House {$number}"]);
        }
        $first = ($this->history)()->assertOk();

        // Act
        $second = ($this->history)(['cursor' => $first->json('meta.next_cursor')]);

        // Assert
        $second->assertOk()->assertJsonPath('data.0.changes.0.new', 'House 10');
    });
});

describe('the choices', function () {
    it('keeps the entries of one subject', function () {
        // Act
        $response = ($this->history)(['area' => 'payments']);

        // Assert
        $response->assertOk()->assertJsonPath('data', []);
    });

    it('keeps the entries of one person', function () {
        // Act
        $response = ($this->history)(['person' => $this->admin->public_id]);

        // Assert
        expect(array_unique($response->assertOk()->json('data.*.changed_by')))->toBe([$this->admin->name]);
    });

    it('keeps the entries of the days asked for', function (string $key, int $days, int $count) {
        // Act
        $response = ($this->history)(['area' => 'customers', 'person' => $this->admin->public_id, $key => now('Asia/Dhaka')->addDays($days)->toDateString()]);

        // Assert
        $response->assertOk()->assertJsonCount($count, 'data');
    })->with([
        'from today' => ['from', 0, 1], 'from tomorrow' => ['from', 1, 0],
        'to today' => ['to', 0, 1], 'to yesterday' => ['to', -1, 0],
    ]);

    it('refuses an unknown subject', function () {
        // Act
        $response = ($this->history)(['area' => 'ledger']);

        // Assert
        $response->assertJsonValidationErrors('area');
    });
});

describe('the words for the records', function () {
    it('can name a record of every table on the page', function (string $entity) {
        // Act
        $names = app(RecordNames::class)->of([$entity => ['0']]);

        // Assert
        expect($names)->toBe([]);
    })->with(array_merge(...array_values(OrganizationHistory::AREAS)));

    it('has a word for every table in both languages', function (string $locale) {
        // Arrange
        $words = json_decode((string) file_get_contents(base_path("frontend/src/locales/{$locale}.json")), true);

        // Act
        $missing = array_filter(array_merge(...array_values(OrganizationHistory::AREAS)), fn (string $entity): bool => ! isset($words["history.entity.{$entity}"]));

        // Assert
        expect($missing)->toBe([]);
    })->with(['bn', 'en']);
});
