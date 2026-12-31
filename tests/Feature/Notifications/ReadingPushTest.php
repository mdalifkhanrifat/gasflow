<?php

/**
 * Push messages about readings (7I-2; owner, 2026-12-31): to the caretakers
 * when a period starts collecting, and to whoever submitted a reading that
 * is sent back. After the change is saved, once, only to who may still act.
 */

use App\Enums\Notifications\PushEvent;
use App\Exceptions\Notifications\PushServiceUnavailable;
use App\Jobs\Notifications\SendPush;
use App\Models\User;
use App\Services\Notifications\PushSubscription;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\PushService;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->organizationId = TestRecords::organization();
    $this->buildingId = TestRecords::building($this->organizationId, ['name' => 'Rose Villa', 'timezone' => 'Asia/Dhaka']);
    $this->periodId = TestRecords::readingPeriod($this->buildingId, 1, [
        'period_year' => 2026, 'period_month' => 11, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30',
    ]);
    $this->url = '/api/v1/buildings/'.DB::table('buildings')->where('id', $this->buildingId)->value('public_id')."/reading-periods/{$this->periodId}";
});

/**
 * A member with a role in the test's building and a phone that gets messages.
 *
 * @param  array<string, mixed>  $attributes
 */
function pushMember(string $role, array $attributes = [], ?PushSubscription $phone = null): User
{
    $user = User::factory()->withTwoFactor()->create($attributes);
    TestRecords::buildingRole(TestRecords::membership(test()->organizationId, $user->id), test()->buildingId, $role);
    phoneOf($user, $phone ?? PushService::subscription());

    return $user;
}

function phoneOf(User $user, PushSubscription $phone): int
{
    return (int) DB::table('user_devices')->insertGetId([
        'user_id' => $user->id, 'device_uuid' => (string) Str::uuid(), 'client_type' => 'pwa', 'platform' => 'android',
        'push_provider' => 'webpush', 'push_token_encrypted' => encrypt($phone->toToken(), false),
    ]);
}

function startReadings(User $manager): void
{
    test()->actingAs($manager)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => test()->organizationId, 'building_id' => null]]);
    useAppRole();
    test()->putJson(test()->url.'/status', ['status' => 'collecting'])->assertOk();
    DB::statement('RESET ROLE');
}

/** Runs the queued message to a user again, as a worker without any context. */
function deliverAgain(User $user): void
{
    nextRequest();
    setDatabaseContext(['organization_id' => '']);
    useAppRole();
    try {
        dispatch_sync(new SendPush($user->id, test()->organizationId, test()->buildingId, PushEvent::ReadingsStarted, 'period:'.test()->periodId, ['first' => '2026-11-28', 'last' => '2026-12-02']));
    } finally {
        DB::statement('RESET ROLE');
    }
}

/** @return list<object> */
function pushesTo(User $user): array
{
    return DB::table('notifications')->where('user_id', $user->id)->orderBy('id')->get()->all();
}

describe('when readings start', function () {
    it('tells the caretaker of the building, in their language', function (string $locale, string $text) {
        // Arrange
        $service = PushService::answering(201);
        $caretaker = pushMember('building.caretaker', ['locale' => $locale]);
        $manager = pushMember('building.manager');

        // Act
        startReadings($manager);

        // Assert
        $sent = pushesTo($caretaker);
        expect($sent)->toHaveCount(1)
            ->and($sent[0]->status)->toBe('sent')
            ->and($sent[0]->locale)->toBe($locale)
            ->and($sent[0]->message)->toContain('Rose Villa')->toContain($text)->not->toContain('{')
            ->and($service->requests)->toHaveCount(1);
    })->with(['Bangla' => ['bn', '২৫ নভেম্বর'], 'English' => ['en', '25 November']]);

    it('sends it encrypted, signed with the key of the installation', function () {
        // Arrange
        $service = PushService::answering(201);
        pushMember('building.caretaker');

        // Act
        startReadings(pushMember('building.manager'));

        // Assert
        $request = $service->requests[0];
        expect($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
            ->and($request->getHeaderLine('Authorization'))->toContain(config('push.public_key'))
            ->and((string) $request->getBody())->not->toContain('Rose Villa');
    });

    it('does not tell the manager, or a caretaker of another building', function () {
        // Arrange
        PushService::answering();
        $manager = pushMember('building.manager');
        $elsewhere = User::factory()->withTwoFactor()->create();
        TestRecords::buildingRole(TestRecords::membership($this->organizationId, $elsewhere->id), TestRecords::building($this->organizationId), 'building.caretaker');
        phoneOf($elsewhere, PushService::subscription());

        // Act
        startReadings($manager);

        // Assert
        expect([...pushesTo($manager), ...pushesTo($elsewhere)])->toBe([]);
    });

    it('puts only ids and dates on the queue', function () {
        // Arrange
        PushService::answering();
        Queue::fake();
        $caretaker = pushMember('building.caretaker');

        // Act
        startReadings(pushMember('building.manager'));

        // Assert
        Queue::assertPushed(SendPush::class, 1);
        Queue::assertPushed(fn (SendPush $job): bool => $job->userId === $caretaker->id
            && $job->buildingId === $this->buildingId && array_keys($job->days) === ['first', 'last']);
    });

    it('starts them all the same when the push service is down', function () {
        // Arrange
        PushService::answering(503);
        $caretaker = pushMember('building.caretaker');

        // Act
        startReadings(pushMember('building.manager'));

        // Assert
        expect(DB::table('reading_periods')->where('id', $this->periodId)->value('status'))->toBe('collecting')
            ->and(pushesTo($caretaker)[0]->status)->toBe('failed');
    });

    it('sends nothing while push is not set up', function () {
        // Arrange
        $service = PushService::answering();
        config(['push.private_key' => null]);
        $caretaker = pushMember('building.caretaker');

        // Act
        startReadings(pushMember('building.manager'));

        // Assert
        expect($service->requests)->toBe([])->and(pushesTo($caretaker))->toBe([]);
    });
});

describe('delivering', function () {
    it('sends to every phone of the user as one message', function () {
        // Arrange
        $service = PushService::answering(201, 201);
        $caretaker = pushMember('building.caretaker');
        phoneOf($caretaker, PushService::subscription('https://updates.push.services.mozilla.com/wpush/v2/x'));

        // Act
        deliverAgain($caretaker);

        // Assert
        expect($service->requests)->toHaveCount(2)->and(pushesTo($caretaker))->toHaveCount(1);
    });

    it('does not send again what was sent', function () {
        // Arrange
        $service = PushService::answering(201, 201);
        $caretaker = pushMember('building.caretaker');
        deliverAgain($caretaker);

        // Act
        deliverAgain($caretaker);

        // Assert
        expect($service->requests)->toHaveCount(1);
    });

    it('fails for the queue to try again when the service is busy', function () {
        // Arrange
        PushService::answering(429);
        $caretaker = pushMember('building.caretaker');

        // Act
        $deliver = fn () => deliverAgain($caretaker);

        // Assert
        expect($deliver)->toThrow(PushServiceUnavailable::class)
            ->and(pushesTo($caretaker)[0]->status)->toBe('failed');
    });

    it('sends on the next try what failed before', function () {
        // Arrange
        PushService::answering(503, 201);
        $caretaker = pushMember('building.caretaker');
        rescue(fn () => deliverAgain($caretaker), report: false);

        // Act
        deliverAgain($caretaker);

        // Assert
        expect(pushesTo($caretaker))->toHaveCount(1)
            ->and([pushesTo($caretaker)[0]->status, pushesTo($caretaker)[0]->error_message])->toBe(['sent', null]);
    });

    it('forgets a subscription that ended', function (int $status) {
        // Arrange
        PushService::answering($status);
        $caretaker = pushMember('building.caretaker');

        // Act
        deliverAgain($caretaker);

        // Assert
        expect(DB::table('user_devices')->where('user_id', $caretaker->id)->value('push_provider'))->toBeNull();
    })->with([404, 410]);

    it('keeps the subscription and does not try again when the message is refused', function () {
        // Arrange
        PushService::answering(403);
        $caretaker = pushMember('building.caretaker');

        // Act
        deliverAgain($caretaker);

        // Assert
        expect(DB::table('user_devices')->where('user_id', $caretaker->id)->value('push_provider'))->toBe('webpush')
            ->and(pushesTo($caretaker)[0]->status)->toBe('failed');
    });

    it('leaves out who lost the role meanwhile', function () {
        // Arrange
        $service = PushService::answering(201);
        $caretaker = pushMember('building.caretaker');
        DB::table('organization_memberships')->where('user_id', $caretaker->id)->update(['status' => 'suspended']);

        // Act
        deliverAgain($caretaker);

        // Assert
        expect($service->requests)->toBe([])->and(pushesTo($caretaker))->toBe([]);
    });

    it('leaves out a revoked phone', function () {
        // Arrange
        $service = PushService::answering(201);
        $caretaker = pushMember('building.caretaker');
        DB::table('user_devices')->where('user_id', $caretaker->id)->update(['status' => 'revoked']);

        // Act
        deliverAgain($caretaker);

        // Assert
        expect($service->requests)->toBe([]);
    });
});

describe('when a reading is sent back', function () {
    /** A reading of a new meter, submitted by the user in the collecting period. */
    function submittedBy(User $user): int
    {
        DB::table('reading_periods')->where('id', test()->periodId)->update(['status' => 'collecting']);
        $meterId = TestRecords::meter(test()->buildingId, ['meter_number' => 'M-1']);
        $placementId = TestRecords::meterAssignment($meterId, TestRecords::flat(test()->buildingId), '2026-10-01', ['opening_reading' => 100]);

        return TestRecords::meterReading(test()->periodId, $meterId, [
            'current_reading' => 130, 'consumption' => 30,
            'meter_assignment_id' => $placementId, 'previous_reading' => 100, 'submitted_by' => $user->id,
            'reading_taken_at' => '2026-11-30 10:00:00+06', 'status' => 'submitted',
        ]);
    }

    function decideReadingAs(User $manager, int $readingId, string $decision): void
    {
        test()->actingAs($manager)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => test()->organizationId, 'building_id' => null]]);
        useAppRole();
        test()->putJson(test()->url."/readings/{$readingId}/decision", ['decision' => $decision, 'reason' => 'Digits are swapped'])->assertOk();
        DB::statement('RESET ROLE');
    }

    it('tells whoever submitted it, without the reason', function () {
        // Arrange
        PushService::answering(201);
        $caretaker = pushMember('building.caretaker', ['locale' => 'en']);
        $readingId = submittedBy($caretaker);

        // Act
        decideReadingAs(pushMember('building.manager'), $readingId, 'correction_requested');

        // Assert
        $sent = pushesTo($caretaker);
        expect($sent)->toHaveCount(1)
            ->and([$sent[0]->event_code, $sent[0]->status])->toBe(['meter_reading.returned', 'sent'])
            ->and($sent[0]->message)->toContain('Rose Villa')->not->toContain('swapped')->not->toContain('M-1');
    });

    it('says nothing when it is rejected', function () {
        // Arrange
        PushService::answering();
        $caretaker = pushMember('building.caretaker');
        $readingId = submittedBy($caretaker);

        // Act
        decideReadingAs(pushMember('building.manager'), $readingId, 'rejected');

        // Assert
        expect(pushesTo($caretaker))->toBe([]);
    });
});
