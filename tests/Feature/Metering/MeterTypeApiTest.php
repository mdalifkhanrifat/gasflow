<?php

/**
 * The meter type catalogue (Phase 7B, D80): the active types for every
 * signed-in user; the switched-off ones, new types, names and switching for
 * platform.catalogue.manage; the type main stays active (V7.53). Under
 * row-level security and by the application alone.
 */

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\PlanCatalogueReaders as Readers;
use Tests\Support\TestRecords;

dataset('meter type layers', Readers::LAYERS);

/**
 * @return list<string> the codes the answer lists, in order
 */
function meterTypeCodesIn(TestResponse $response): array
{
    /** @var list<string> */
    return array_column($response->json('data'), 'code');
}

function switchedOffMeterType(string $code = 'sub_meter'): void
{
    DB::table('meter_type_catalog')->where('code', $code)->update(['status' => 'inactive']);
}

describe('reading the catalogue', function () {
    it('lists the active types by name for a signed-in member', function (bool $rowLevelSecurity) {
        // Arrange
        switchedOffMeterType();
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->getJson('/api/v1/meter-types');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.0.code', 'common_area')
            ->assertJsonPath('data.0.name', ['bn' => 'কমন এরিয়া মিটার', 'en' => 'Common Area Meter']);
        expect(meterTypeCodesIn($response))->toBe(['common_area', 'main']);
    })->with('meter type layers');

    it('adds the switched-off types for a catalogue manager', function (bool $rowLevelSecurity) {
        // Arrange
        switchedOffMeterType();
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->getJson('/api/v1/meter-types');

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.2.code', 'sub_meter')
            ->assertJsonPath('data.2.status', 'inactive')
            ->assertJsonPath('data.2.is_active', false)
            ->assertJsonPath('data.1.is_retained', true);
        expect(meterTypeCodesIn($response))->toBe(['common_area', 'main', 'sub_meter']);
    })->with('meter type layers');

    it('leaves out a deleted type', function () {
        // Arrange
        DB::table('meter_type_catalog')->where('code', 'common_area')->delete();
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->getJson('/api/v1/meter-types');

        // Assert
        expect(meterTypeCodesIn($response))->toBe(['main', 'sub_meter']);
    });

    it('is not for a guest', function () {
        // Act
        $response = $this->getJson('/api/v1/meter-types');

        // Assert
        $response->assertUnauthorized();
    });
});

describe('a new meter type', function () {
    it('is added with its name and description in both languages', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->postJson('/api/v1/meter-types', [
            'code' => 'bulk',
            'name' => ['en' => 'Bulk Meter', 'bn' => 'বাল্ক মিটার'],
            'description' => ['en' => 'Supply into a tank'],
        ]);

        // Assert
        $response->assertCreated()
            ->assertJsonPath('data.code', 'bulk')
            ->assertJsonPath('data.name', ['bn' => 'বাল্ক মিটার', 'en' => 'Bulk Meter'])
            ->assertJsonPath('data.description', ['bn' => 'Supply into a tank', 'en' => 'Supply into a tank'])
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_retained', false);
    })->with('meter type layers');

    it('refuses a code already taken, also by a deleted type', function (string $code) {
        // Arrange
        DB::table('meter_type_catalog')->where('code', 'common_area')->delete();
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/meter-types', ['code' => $code, 'name' => ['en' => 'Again']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['code']);
    })->with(['main', 'common_area']);

    it('refuses a code that is not lower case letters, digits and underscores', function (string $code) {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/meter-types', ['code' => $code, 'name' => ['en' => 'Bulk']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['code']);
    })->with(['Bulk', 'bulk-meter', '1bulk', 'b']);

    it('needs an English name, named in the user\'s language', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->postJson('/api/v1/meter-types', ['code' => 'bulk', 'name' => ['bn' => 'বাল্ক মিটার']]);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['name.en' => 'ইংরেজি নাম']);
    });

    it('is refused to an organization admin', function (bool $rowLevelSecurity) {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, $rowLevelSecurity, $organizationId);

        // Act
        $response = $this->postJson('/api/v1/meter-types', ['code' => 'bulk', 'name' => ['en' => 'Bulk']]);

        // Assert
        $response->assertForbidden();
    })->with('meter type layers');
});

describe('a meter type\'s name and description', function () {
    it('change in both languages, and with no translation left it falls back to English', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);

        // Act
        $response = $this->putJson('/api/v1/meter-types/main', [
            'name' => ['en' => 'Main gas meter', 'bn' => null],
            'description' => ['en' => 'The building\'s supply meter'],
        ]);

        // Assert
        $response->assertOk()
            ->assertJsonPath('data.name', ['bn' => 'Main gas meter', 'en' => 'Main gas meter'])
            ->assertJsonPath('data.description.en', 'The building\'s supply meter');
    })->with('meter type layers');

    it('belong to a known type', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->putJson('/api/v1/meter-types/ghost', ['name' => ['en' => 'Ghost']]);

        // Assert
        $response->assertNotFound();
    });

    it('are not changed by a manager of a building', function () {
        // Arrange
        $manager = User::factory()->withTwoFactor()->create();
        $buildingId = TestRecords::building();
        $organizationId = (int) DB::table('buildings')->where('id', $buildingId)->value('tenant_organization_id');
        TestRecords::buildingRole(TestRecords::membership($organizationId, $manager->id), $buildingId, 'building.manager');
        Readers::signIn($manager, organizationId: $organizationId);

        // Act
        $response = $this->putJson('/api/v1/meter-types/main', ['name' => ['en' => 'Mine']]);

        // Assert
        $response->assertForbidden();
    });
});

describe('switching a meter type', function () {
    it('turns it off and on again', function (bool $rowLevelSecurity) {
        // Arrange
        Readers::signIn(Readers::platformStaff(), $rowLevelSecurity);
        $this->putJson('/api/v1/meter-types/sub_meter/status', ['status' => 'inactive'])->assertOk();

        // Act
        $response = $this->putJson('/api/v1/meter-types/sub_meter/status', ['status' => 'active']);

        // Assert
        $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.is_active', true);
    })->with('meter type layers');

    it('keeps the meters of a switched-off type', function () {
        // Arrange
        $meterId = TestRecords::meter(overrides: ['meter_type' => 'common_area']);
        Readers::signIn(Readers::platformStaff(), rowLevelSecurity: false);

        // Act
        $response = $this->putJson('/api/v1/meter-types/common_area/status', ['status' => 'inactive']);

        // Assert
        $response->assertOk()->assertJsonPath('data.is_active', false);
        expect(DB::table('meters')->where('id', $meterId)->value('meter_type'))->toBe('common_area');
    });

    it('never turns off the type main, and says why in the user\'s language', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->putJson('/api/v1/meter-types/main/status', ['status' => 'inactive']);

        // Assert
        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['status' => 'সিস্টেম এই মিটারের ধরনের উপর নির্ভর করে']);
        expect(DB::table('meter_type_catalog')->where('code', 'main')->value('is_active'))->toBeTrue();
    });

    it('takes only active or inactive', function () {
        // Arrange
        Readers::signIn(Readers::platformStaff());

        // Act
        $response = $this->putJson('/api/v1/meter-types/sub_meter/status', ['status' => 'archived']);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors(['status']);
    });

    it('is refused to an organization admin', function () {
        // Arrange
        [$admin, $organizationId] = Readers::organizationAdmin();
        Readers::signIn($admin, organizationId: $organizationId);

        // Act
        $response = $this->putJson('/api/v1/meter-types/sub_meter/status', ['status' => 'inactive']);

        // Assert
        $response->assertForbidden();
    });
});
