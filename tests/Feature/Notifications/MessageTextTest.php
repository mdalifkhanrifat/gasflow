<?php

/**
 * The organization's own texts of its messages to customers (Phase 10C-2,
 * V7.80): worded by its administrator, in use before the platform's.
 */

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Models\Notifications\NotificationTemplate;
use App\Models\User;
use App\Services\Tenancy\TenantChoice;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\TestRecords;

beforeEach(function () {
    $this->url = '/api/v1/tenancy/message-texts';
    $this->sms = "{$this->url}/invoice.issued/sms/en";
    // Signs a member in with the role, in the organization, as the runtime role.
    $this->signIn = function (int $organizationId, string $role = 'organization.admin'): void {
        DB::statement('RESET ROLE');
        $user = User::factory()->withTwoFactor()->create();
        TestRecords::membershipRole(TestRecords::membership($organizationId, $user->id), $role);
        $this->actingAs($user)->withSession([TenantChoice::SESSION_KEY => ['organization_id' => $organizationId, 'building_id' => null]]);
        useAppRole();
    };
    $this->organizationId = TestRecords::organization();
    $this->ownTexts = function (): array {
        DB::statement('RESET ROLE');

        return DB::table('notification_templates')->where('organization_id', $this->organizationId)->orderBy('version_no')->get(['version_no', 'body', 'is_active'])
            ->map(fn (object $row): array => [$row->version_no, $row->body, $row->is_active])->all();
    };
});

describe('reading the texts', function () {
    it('lists one of each event, channel and language', function () {
        // Arrange
        ($this->signIn)($this->organizationId, 'organization.vendor_staff');

        // Act
        $texts = $this->getJson($this->url)->assertOk()->json('data');

        // Assert
        expect(array_map(fn (array $text): string => "{$text['event']} {$text['channel']} {$text['locale']}", $texts))->toBe([
            'invoice.due_soon sms bn', 'invoice.due_soon sms en', 'invoice.due_soon email bn', 'invoice.due_soon email en',
            'invoice.issued sms bn', 'invoice.issued sms en', 'invoice.issued email bn', 'invoice.issued email en',
            'invoice.overdue sms bn', 'invoice.overdue sms en', 'invoice.overdue email bn', 'invoice.overdue email en',
            'payment.received sms bn', 'payment.received sms en', 'payment.received email bn', 'payment.received email en',
        ]);
    });

    it('gives a sample of every placeholder the platform uses', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $texts = $this->getJson($this->url)->json('data');

        // Assert
        foreach ($texts as $text) {
            preg_match_all('/\{(\w+)\}/', $text['subject'].$text['body'], $used);
            expect(array_keys($text['samples']))->toContain(...$used[1]);
        }
    });

    it('is refused outside an organization', function () {
        // Arrange
        $this->actingAs(User::factory()->withTwoFactor()->create());

        // Act
        $response = $this->getJson($this->url);

        // Assert
        $response->assertForbidden();
    });
});

describe('wording a text', function () {
    it('puts the own text in use', function () {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $this->putJson($this->sms, ['body' => 'Pay {due} by {due_day}'])->assertOk()->assertJsonPath('data.own', true);

        // Assert
        expect(NotificationTemplate::forCustomer(CustomerEvent::BillIssued, MessageChannel::Sms, 'en', $this->organizationId)->body)->toBe('Pay {due} by {due_day}');
    });

    it('keeps the text before as an ended version', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $this->putJson($this->sms, ['body' => 'First'])->assertOk();

        // Act
        $this->putJson($this->sms, ['body' => 'Second'])->assertOk();

        // Assert
        expect(($this->ownTexts)())->toBe([[1, 'First', false], [2, 'Second', true]]);
    });

    it('goes back to the platform\'s text', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $platforms = $this->getJson($this->url)->json('data.5.body');
        $this->putJson($this->sms, ['body' => 'Mine'])->assertOk();

        // Act
        $response = $this->deleteJson($this->sms);

        // Assert
        $response->assertOk()->assertJsonPath('data.own', false)->assertJsonPath('data.body', $platforms);
    });

    it('can be worded again after going back', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $this->putJson($this->sms, ['body' => 'Mine'])->assertOk();
        $this->deleteJson($this->sms)->assertOk();

        // Act
        $this->putJson($this->sms, ['body' => 'Mine again'])->assertOk();

        // Assert
        expect(($this->ownTexts)())->toBe([[1, 'Mine', false], [2, 'Mine again', true]]);
    });

    it('does not change what another organization sends', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        $this->putJson($this->sms, ['body' => 'Mine'])->assertOk();
        DB::statement('RESET ROLE');
        ($this->signIn)(TestRecords::organization());

        // Act
        $text = $this->getJson($this->url)->json('data.5');

        // Assert
        expect([$text['own'], $text['body'] === 'Mine'])->toBe([false, false]);
    });

    it('refuses a text that would not work', function (string $address, array $text, string $field) {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $response = $this->putJson("{$this->url}/{$address}", $text);

        // Assert
        $response->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'no text' => ['invoice.issued/sms/en', ['body' => ''], 'body'],
        'an unknown placeholder' => ['invoice.issued/sms/en', ['body' => 'Pay {amuont}'], 'body'],
        'a placeholder of the other event' => ['payment.received/sms/en', ['body' => 'Due {due_day}'], 'body'],
        'an open brace' => ['invoice.issued/sms/en', ['body' => 'Pay {due'], 'body'],
        'an SMS too long' => ['invoice.issued/sms/en', ['body' => str_repeat('a', 301)], 'body'],
        'an SMS with a subject' => ['invoice.issued/sms/en', ['subject' => 'Bill', 'body' => 'Pay'], 'subject'],
        'an email without one' => ['invoice.issued/email/en', ['body' => 'Pay'], 'subject'],
        'an unknown placeholder in the subject' => ['invoice.issued/email/en', ['subject' => '{x}', 'body' => 'Pay'], 'subject'],
    ]);

    it('knows no other text', function (string $address) {
        // Arrange
        ($this->signIn)($this->organizationId);

        // Act
        $response = $this->putJson("{$this->url}/{$address}", ['subject' => 'x', 'body' => 'x']);

        // Assert
        $response->assertNotFound();
    })->with(['meter_reading.returned/sms/en', 'invoice.issued/push/en', 'invoice.issued/email/fr']);

    it('is refused to who may not change the organization', function (string $method) {
        // Arrange
        ($this->signIn)($this->organizationId, 'organization.vendor_staff');

        // Act
        $response = $this->json($method, $this->sms, ['body' => 'Mine']);

        // Assert
        $response->assertForbidden();
    })->with(['PUT', 'DELETE']);
});

describe('the database', function () {
    it('refuses a text the app may not write', function (string $role, array $row) {
        // Arrange
        ($this->signIn)($this->organizationId, $role);
        $this->getJson($this->url)->assertOk();
        setDatabaseContext(['user_id' => auth()->id(), 'organization_id' => $this->organizationId]);

        // Act & Assert
        expect(fn () => DB::table('notification_templates')->insert($row + [
            'organization_id' => $this->organizationId, 'event_code' => 'invoice.issued', 'channel' => 'sms', 'locale' => 'en', 'body' => 'x',
        ]))->toThrow(QueryException::class, 'row-level security policy for table "notification_templates"');
    })->with([
        'by staff' => ['organization.vendor_staff', []],
        'of the platform' => ['organization.admin', ['organization_id' => null, 'version_no' => 2]],
        'of a push notice' => ['organization.admin', ['channel' => 'push']],
        'of another event' => ['organization.admin', ['event_code' => 'meter_reading.returned']],
    ]);

    it('lets an administrator write one', function () {
        // Arrange
        ($this->signIn)($this->organizationId);
        setDatabaseContext(['user_id' => auth()->id(), 'organization_id' => $this->organizationId]);

        // Act
        $written = DB::table('notification_templates')->insert([
            'organization_id' => $this->organizationId, 'event_code' => 'invoice.issued', 'channel' => 'sms', 'locale' => 'en', 'body' => 'x',
        ]);

        // Assert
        expect($written)->toBeTrue();
    });
});
