<?php

/**
 * Phase 7I-1 (design V7.59): a notification to a user is their own and sent
 * once per event, a revoked device loses its push subscription
 * (LifecycleSchema::clearWhenStatus()), and the app only reads templates.
 */

use App\Services\Lifecycle\LifecycleSchema;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TestRecords;

/**
 * Two plain members of one organization and its building.
 *
 * @return array{organization: int, building: int, recipient: int, colleague: int}
 */
function notifiedWorld(): array
{
    $organizationId = TestRecords::organization();
    [$recipientId, $colleagueId] = [TestRecords::user(), TestRecords::user()];
    TestRecords::membership($organizationId, $recipientId);
    TestRecords::membership($organizationId, $colleagueId);

    return [
        'organization' => $organizationId, 'building' => TestRecords::building($organizationId),
        'recipient' => $recipientId, 'colleague' => $colleagueId,
    ];
}

/** Works as the user from here on, as the runtime role; without an organization when none is given. */
function workAsNotified(int $userId, ?int $organizationId): void
{
    setDatabaseContext(['user_id' => $userId, 'organization_id' => $organizationId]);
    useAppRole();
}

/**
 * @param  array{building: int, recipient: int}  $world
 * @param  array<string, mixed>  $overrides
 */
function pushTo(array $world, array $overrides = []): int
{
    return (int) DB::table('notifications')->insertGetId([
        'building_id' => $world['building'], 'user_id' => $world['recipient'], 'channel' => 'push',
        'event_code' => 'meter_reading.returned', 'dedupe_key' => 'reading:1', 'message' => 'Read again',
        ...$overrides,
    ]);
}

/** @param  array<string, mixed>  $values */
function pushDevice(array $values = []): int
{
    return (int) DB::table('user_devices')->insertGetId([
        'user_id' => TestRecords::user(), 'device_uuid' => (string) Str::uuid(), 'client_type' => 'pwa', 'platform' => 'android',
        'push_provider' => 'webpush', 'push_token_encrypted' => 'encrypted',
        ...$values,
    ]);
}

describe('a notification to a user', function () {
    it('is written and sent as its recipient, also without a chosen organization', function (bool $withOrganization) {
        // Arrange
        $world = notifiedWorld();
        workAsNotified($world['recipient'], $withOrganization ? $world['organization'] : null);

        // Act
        $id = pushTo($world);
        DB::table('notifications')->where('id', $id)->update(['status' => 'sending']);
        DB::table('notifications')->where('id', $id)->update(['status' => 'sent', 'sent_at' => now()]);

        // Assert
        expect(DB::table('notifications')->where('id', $id)->value('status'))->toBe('sent');
    })->with(['with an organization' => [true], 'without one' => [false]]);

    it('is not written by somebody else', function () {
        // Arrange
        $world = notifiedWorld();
        workAsNotified($world['colleague'], $world['organization']);

        // Act & Assert
        expect(fn () => pushTo($world))->toThrow(QueryException::class, 'row-level security policy for table "notifications"');
    });

    it('is neither seen nor changed by somebody else', function () {
        // Arrange
        $world = notifiedWorld();
        pushTo($world);
        workAsNotified($world['colleague'], $world['organization']);

        // Act
        $changed = DB::table('notifications')->update(['message' => 'changed']);

        // Assert
        expect([$changed, DB::table('notifications')->count()])->toBe([0, 0]);
    });

    it('is not seen without a user', function () {
        // Arrange
        $world = notifiedWorld();
        pushTo($world);

        // Act
        setDatabaseContext(['user_id' => '', 'organization_id' => $world['organization']]);
        useAppRole();

        // Assert
        expect(DB::table('notifications')->count())->toBe(0);
    });

    it('still needs a user of its building', function () {
        // Arrange
        $world = notifiedWorld();
        $strangerId = TestRecords::user();
        workAsNotified($strangerId, null);

        // Act & Assert
        expect(fn () => pushTo($world, ['user_id' => $strangerId]))->toThrow(QueryException::class, "User {$strangerId} is not a member");
    });
});

describe('a notification to a customer', function () {
    it('stays with the organization', function () {
        // Arrange
        $world = notifiedWorld();
        $customerId = TestRecords::customer($world['organization']);
        workAsNotified($world['colleague'], $world['organization']);

        // Act
        DB::table('notifications')->insert([
            'building_id' => $world['building'], 'customer_id' => $customerId,
            'channel' => 'sms', 'event_code' => 'invoice.issued', 'message' => 'Your bill is ready',
        ]);

        // Assert
        expect(DB::table('notifications')->where('customer_id', $customerId)->count())->toBe(1);
    });
});

describe('the event of a notification', function () {
    it('reaches a user once per channel', function () {
        // Arrange
        $world = notifiedWorld();
        pushTo($world);

        // Act & Assert
        expect(fn () => pushTo($world))->toThrow(QueryException::class, 'uq_notifications_user_event');
    });

    it('reaches another user, or comes again about something else', function (Closure $other) {
        // Arrange
        $world = notifiedWorld();
        pushTo($world);

        // Act
        pushTo($world, $other($world));

        // Assert
        expect(DB::table('notifications')->where('building_id', $world['building'])->count())->toBe(2);
    })->with([
        'another user' => [fn (array $world) => ['user_id' => $world['colleague']]],
        'another reading' => [fn () => ['dedupe_key' => 'reading:2']],
        'another event' => [fn () => ['event_code' => 'reading_period.collecting']],
    ]);

    it('is named on a push', function () {
        // Arrange
        $world = notifiedWorld();

        // Act & Assert
        expect(fn () => pushTo($world, ['dedupe_key' => null]))->toThrow(QueryException::class, 'ck_notifications_push_dedupe');
    });

    it('is fixed once it is being sent', function () {
        // Arrange
        $id = pushTo(notifiedWorld());
        DB::table('notifications')->where('id', $id)->update(['status' => 'sending']);

        // Act & Assert
        expect(fn () => DB::table('notifications')->where('id', $id)->update(['dedupe_key' => 'reading:2']))
            ->toThrow(QueryException::class, 'dedupe_key can no longer change');
    });
});

describe('a revoked device', function () {
    it('loses its push subscription', function () {
        // Arrange
        $id = pushDevice();

        // Act
        DB::table('user_devices')->where('id', $id)->update(['status' => 'revoked']);

        // Assert
        $row = DB::table('user_devices')->where('id', $id)->first();
        expect([$row->push_provider, $row->push_token_encrypted])->toBe([null, null]);
    });

    it('does not get one again', function () {
        // Arrange
        $id = pushDevice(['status' => 'revoked']);

        // Act
        DB::table('user_devices')->where('id', $id)->update(['push_provider' => 'webpush', 'push_token_encrypted' => 'again']);

        // Assert
        expect(DB::table('user_devices')->where('id', $id)->value('push_token_encrypted'))->toBeNull();
    });

    it('is the only one: any other keeps its subscription', function () {
        // Arrange
        $id = pushDevice();

        // Act
        DB::table('user_devices')->where('id', $id)->update(['last_seen_at' => now()]);

        // Assert
        expect(DB::table('user_devices')->where('id', $id)->value('push_token_encrypted'))->toBe('encrypted');
    });
});

describe('clearWhenStatus', function () {
    it('refuses a rule that names nothing real', function (array $rule, string $error) {
        // Arrange
        [$table, $columns, $statuses] = $rule;

        // Act & Assert
        expect(fn () => LifecycleSchema::clearWhenStatus($table, $columns, $statuses, name: 'x', connection: 'pgsql_migrations'))->toThrow(QueryException::class, $error);
    })->with([
        'table' => [['nowhere', ['push_provider'], ['revoked']], 'Table nowhere is not registered'],
        'column' => [['user_devices', ['nothing'], ['revoked']], 'has no nullable column nothing'],
        'column that must have a value' => [['user_devices', ['platform'], ['revoked']], 'has no nullable column platform'],
        'status' => [['user_devices', ['push_provider'], ['gone']], 'Status gone is not defined for user_devices'],
        'no column' => [['user_devices', [], ['revoked']], 'Name at least one column and one status'],
        'no status' => [['user_devices', ['push_provider'], []], 'Name at least one column and one status'],
    ]);

    it('is declared by migrations only', function () {
        // Arrange
        useAppRole();

        // Act & Assert
        expect(fn () => LifecycleSchema::clearWhenStatus('user_devices', ['push_provider'], ['revoked'], name: 'x'))
            ->toThrow(QueryException::class, 'permission denied for function lifecycle_clear_when_status');
    });
});

describe('the templates', function () {
    it('of the push events are there in every language', function (string $event) {
        // Act
        $locales = DB::table('notification_templates')->whereNull('organization_id')
            ->where(['event_code' => $event, 'channel' => 'push'])->orderBy('locale')->pluck('locale')->all();

        // Assert
        expect($locales)->toBe(DB::table('supported_locales')->orderBy('code')->pluck('code')->all());
    })->with(['reading_period.collecting', 'meter_reading.returned']);

    it('are read by the app', function () {
        // Arrange
        $world = notifiedWorld();
        workAsNotified($world['recipient'], null);

        // Act
        $count = DB::table('notification_templates')->where('channel', 'push')->count();

        // Assert
        expect($count)->toBe(4);
    });

    it('are not written by the app', function (Closure $write) {
        // Arrange
        $world = notifiedWorld();
        DB::table('notification_templates')->insert([
            'organization_id' => $world['organization'], 'event_code' => 'own', 'channel' => 'push', 'locale' => 'en', 'body' => 'x',
        ]);
        workAsNotified($world['colleague'], $world['organization']);

        // Act & Assert
        expect(fn () => $write($world['organization']))->toThrow(QueryException::class, 'row-level security policy for table "notification_templates"');
    })->with([
        'a new one' => [fn (int $organizationId) => DB::table('notification_templates')->insert([
            'organization_id' => $organizationId, 'event_code' => 'new', 'channel' => 'push', 'locale' => 'en', 'body' => 'x',
        ])],
        'a change' => [fn () => DB::table('notification_templates')->where('event_code', 'own')->update(['status' => 'inactive'])],
        'a deletion' => [fn () => DB::table('notification_templates')->where('event_code', 'own')->delete()],
    ]);
});
