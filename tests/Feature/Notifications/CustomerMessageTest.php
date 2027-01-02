<?php

/**
 * Messages to customers about their bills and payments (Phase 10C-1, V7.79).
 * The customer belongs to the building's owner and has a phone and an email;
 * the February bill is 3000 BDT: 100 m3 at 30.
 */

use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use App\Jobs\Notifications\SendCustomerMessage;
use App\Notifications\Customers\CustomerEmail;
use App\Services\Notifications\LoggedSms;
use App\Services\Notifications\SmsSender;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\BillingWorld;
use Tests\Support\TestLicense;
use Tests\Support\TestRecords;

beforeEach(function () {
    TestLicense::install($this->app, ['features' => []]);
    Notification::fake();
    // Takes every text message, or none while it is down.
    $this->sms = new class implements SmsSender
    {
        /** @var list<array{string, string}> */
        public array $sent = [];

        public bool $down = false;

        public function send(string $phone, string $text): string
        {
            throw_if($this->down, RuntimeException::class, 'The provider is down');
            $this->sent[] = [$phone, $text];

            return 'SMS-'.count($this->sent);
        }
    };
    $this->app->instance(SmsSender::class, $this->sms);

    $this->world = new BillingWorld(['module.billing', 'portal.guest_magic_link']);
    $this->world->startBilling();
    DB::table('organizations')->where('id', $this->world->vendorId)->update(['name' => 'City Gas']);
    $this->customer = fn (array $contact) => DB::table('customers')->where('tenant_organization_id', $this->world->ownerId)->update($contact);
    $this->settings = fn (array $settings) => DB::table('organizations')->where('id', $this->world->vendorId)->update(['customer_messages' => json_encode($settings)]);
    $flat = $this->world->flat('A-1');
    ($this->customer)(['phone' => '01712345678', 'email' => 'asma@example.test', 'preferred_locale' => 'en']);
    $periodId = $this->world->february([[$flat, 100]]);

    // Issues the month; gives the id of the one bill.
    $this->issue = function () use ($periodId): int {
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
        foreach (['approved', 'issued'] as $status) {
            $this->putJson("{$cycle}/status", ['status' => $status])->assertOk();
        }

        return (int) DB::table('invoices')->where('building_id', $this->world->buildingId)->value('id');
    };
    // Issued ten days ago (or as given) and due in so many days, as the sweep will find it; gives its id.
    $this->owe = function (int $dueInDays, array $settings = ['invoice.due_soon:sms', 'invoice.overdue:sms'], int $issuedDaysAgo = 10) use ($periodId): int {
        ($this->settings)($settings);
        $this->world->signIn('organization.admin', $this->world->vendorId);
        $cycle = "{$this->world->url}/billing-cycles/".$this->postJson("{$this->world->url}/billing-cycles", ['reading_period_id' => $periodId])->assertCreated()->json('data.id');
        $this->putJson("{$cycle}/status", ['status' => 'approved'])->assertOk();
        DB::statement('RESET ROLE');
        $day = fn (int $days) => now('Asia/Dhaka')->addDays($days);
        DB::table('invoices')->update(['status' => 'issued', 'issued_at' => $day(-$issuedDaysAgo)->startOfDay()->utc(), 'due_at' => $day($dueInDays)->endOfDay()->startOfSecond()->utc()]);

        return (int) DB::table('invoices')->value('id');
    };
    // The daily sweep and its messages, as the scheduler and the worker run them: nobody is signed in.
    $this->remind = function (): void {
        nextRequest();
        setDatabaseContext(['user_id' => '', 'organization_id' => '']);
        useAppRole();
        $this->artisan('notifications:remind-customers')->assertSuccessful();
    };
    $this->pay = fn (float $amount) => $this->postJson("{$this->world->url}/payments", [
        'customer_id' => DB::table('invoices')->value('customer_id'), 'amount' => $amount, 'method' => 'cash', 'received_on' => now('Asia/Dhaka')->toDateString(),
    ])->assertCreated();
    $this->messages = function (): array {
        DB::statement('RESET ROLE');

        return DB::table('notifications')->whereNotNull('customer_id')->orderBy('id')->get()->all();
    };
});

describe('an issued bill', function () {
    it('does not count an SMS as sent without an SMS account', function () {
        // Arrange
        $this->app->bind(SmsSender::class, LoggedSms::class);

        // Act
        ($this->issue)();

        // Assert
        $sms = collect(($this->messages)())->firstWhere('channel', 'sms');
        expect([$sms->status, $sms->sent_at, $sms->provider_reference])->toBe(['cancelled', null, LoggedSms::REFERENCE]);
    });

    it('is told in the vendor\'s own words', function () {
        // Arrange
        DB::table('notification_templates')->insert([
            'organization_id' => $this->world->vendorId, 'event_code' => 'invoice.issued', 'channel' => 'sms', 'locale' => 'en', 'body' => '{customer}: {due} of {total}',
        ]);

        // Act
        ($this->issue)();

        // Assert
        $customer = DB::table('invoices')->value('customer_name_snapshot');
        expect($this->sms->sent)->toBe([['01712345678', "{$customer}: 3,000 of 3,000"]]);
    });

    it('is told by SMS, in the language of the customer', function (string $locale, string $text) {
        // Arrange
        ($this->customer)(['preferred_locale' => $locale]);

        // Act
        ($this->issue)();

        // Assert
        $day = now('Asia/Dhaka')->settings(['locale' => $locale])->isoFormat('OD MMMM');
        $month = today()->setDate(2026, 2, 1)->settings(['locale' => $locale])->isoFormat('MMMM OY');
        expect($this->sms->sent)->toBe([['01712345678', strtr($text, ['{day}' => $day, '{month}' => $month])]]);
    })->with([
        ['en', 'City Gas: BDT 3,000 is due on your gas bill of February 2026. Pay by {day}.'],
        ['bn', 'City Gas: {month} গ্যাস বিল বাকি ৩,০০০ টাকা, শেষ তারিখ {day}'],
    ]);

    it('is told by email, with a link that opens it', function () {
        // Act
        $invoiceId = ($this->issue)();

        // Assert
        Notification::assertSentOnDemand(CustomerEmail::class, function (CustomerEmail $email, array $channels, AnonymousNotifiable $to) use ($invoiceId): bool {
            $mail = $email->toMail($to);
            $hash = DB::table('guest_access_links')->where(['invoice_id' => $invoiceId, 'status' => 'active'])->value('token_hash');

            return $to->routes['mail'] === 'asma@example.test' && $mail->from[1] === 'City Gas'
                && $mail->subject === 'Your gas bill of February 2026' && hash('sha256', explode('#', $mail->actionUrl)[1]) === $hash;
        });
    });

    it('keeps the link out of the kept message', function () {
        // Act
        ($this->issue)();

        // Assert
        expect(json_encode(($this->messages)()))->not->toContain('#');
    });

    it('is told only by the channels switched on', function () {
        // Arrange
        ($this->settings)(['invoice.issued:email']);

        // Act
        ($this->issue)();

        // Assert
        expect($this->sms->sent)->toBe([])
            ->and(array_column(($this->messages)(), 'channel'))->toBe(['email']);
    });

    it('is told to nobody without a phone or email', function () {
        // Arrange
        ($this->customer)(['phone' => null, 'email' => null]);

        // Act
        ($this->issue)();

        // Assert
        expect(($this->messages)())->toBe([]);
    });

    it('is told after the change is committed', function () {
        // Arrange
        Queue::fake();

        // Act
        ($this->issue)();

        // Assert
        Queue::assertPushed(SendCustomerMessage::class, 2);
        expect(($this->messages)())->toBe([]);
    });
});

describe('a received payment', function () {
    it('is told by SMS and email', function () {
        // Arrange
        ($this->settings)(['payment.received:sms', 'payment.received:email']);
        ($this->issue)();

        // Act
        ($this->pay)(1000);

        // Assert
        expect($this->sms->sent[0][1])->toStartWith('City Gas: we received BDT 1,000 on ');
        Notification::assertSentOnDemandTimes(CustomerEmail::class, 1);
    });
});

describe('a reminder', function () {
    it('tells of a bill that is due soon or overdue', function (int $dueInDays, string $event, string $start) {
        // Arrange
        ($this->owe)($dueInDays);

        // Act
        ($this->remind)();

        // Assert
        expect($this->sms->sent[0][1] ?? null)->toStartWith($start)
            ->and(array_column(($this->messages)(), 'event_code'))->toBe([$event]);
    })->with([
        'three days before' => [3, 'invoice.due_soon', 'City Gas: BDT 3,000 is still due on your gas bill of February 2026. Pay by '],
        'on the last day' => [0, 'invoice.due_soon', 'City Gas: BDT 3,000 is still due'],
        'the day after' => [-1, 'invoice.overdue', 'City Gas: BDT 3,000 on your gas bill of February 2026 was due on '],
        'six days after' => [-6, 'invoice.overdue', 'City Gas: BDT 3,000 on your gas bill'],
    ]);

    it('is not sent', function (int $dueInDays, array $settings, int $issuedDaysAgo) {
        // Arrange
        ($this->owe)($dueInDays, $settings, $issuedDaysAgo);

        // Act
        ($this->remind)();

        // Assert
        expect(($this->messages)())->toBe([]);
    })->with([
        'four days before' => [4, ['invoice.due_soon:sms'], 10],
        'of a bill overdue for more than a week' => [-8, ['invoice.overdue:sms'], 20],
        'of a bill just issued' => [2, ['invoice.due_soon:sms'], 0],
        'until it is switched on' => [1, ['invoice.issued:sms', 'invoice.overdue:sms'], 10],
    ]);

    it('is sent once, however often the sweep runs', function () {
        // Arrange
        ($this->owe)(2);
        ($this->remind)();

        // Act
        ($this->remind)();

        // Assert
        expect($this->sms->sent)->toHaveCount(1);
    });

    it('is tried again the next day when it failed', function () {
        // Arrange
        ($this->owe)(2);
        $this->sms->down = true;
        rescue(fn () => ($this->remind)(), report: false);
        DB::statement('RESET ROLE');
        $failed = DB::table('notifications')->where('event_code', 'invoice.due_soon')->value('status');
        $this->sms->down = false;

        // Act
        ($this->remind)();

        // Assert
        expect([$failed, ($this->messages)()[0]->status])->toBe(['failed', 'sent']);
    });

    it('names what is left of a partly paid bill', function () {
        // Arrange
        $invoiceId = ($this->owe)(2);
        TestRecords::payInvoice($invoiceId, 1000);

        // Act
        ($this->remind)();

        // Assert
        expect($this->sms->sent[0][1])->toContain('BDT 2,000');
    });

    it('is not sent of a bill paid while it waited', function () {
        // Arrange
        Queue::fake();
        $invoiceId = ($this->owe)(2);
        ($this->remind)();
        DB::statement('RESET ROLE');
        TestRecords::payInvoice($invoiceId, 3000);
        $job = Queue::pushed(SendCustomerMessage::class)->sole();
        useAppRole();

        // Act
        $this->app->call([$job, 'handle']);

        // Assert
        expect($this->sms->sent)->toBe([]);
    });

    it('comes by email without a link, and leaves the one the customer has', function () {
        // Arrange
        ($this->issue)();
        DB::statement('RESET ROLE');
        ($this->settings)(['invoice.overdue:email']);
        DB::table('invoices')->update(['due_at' => now()->subHour()]);

        // Act
        ($this->remind)();

        // Assert
        DB::statement('RESET ROLE');
        Notification::assertSentOnDemand(CustomerEmail::class, fn (CustomerEmail $email, array $channels, AnonymousNotifiable $to): bool => $email->toMail($to)->subject === 'Your gas bill of February 2026 is overdue' && $email->toMail($to)->actionUrl === null);
        expect(DB::table('guest_access_links')->pluck('status')->all())->toBe(['active']);
    });

    it('goes out every day at ten in Dhaka', function () {
        // Act
        $event = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => str_contains((string) $event->command, 'notifications:remind-customers'));

        // Assert
        expect([$event->expression, $event->timezone])->toBe(['0 10 * * *', 'Asia/Dhaka']);
    });
});

describe('trying again', function () {
    beforeEach(function () {
        // Runs the message about the bill as a worker, without any context.
        $this->run = function (int $invoiceId, int $actorId): void {
            nextRequest();
            setDatabaseContext(['user_id' => '', 'organization_id' => '']);
            useAppRole();
            dispatch_sync(new SendCustomerMessage(CustomerEvent::BillIssued, MessageChannel::Sms, $invoiceId, $this->world->vendorId, $actorId));
        };
    });

    it('sends nothing twice', function () {
        // Arrange
        $invoiceId = ($this->issue)();

        // Act
        ($this->run)($invoiceId, (int) auth()->id());

        // Assert
        expect($this->sms->sent)->toHaveCount(1);
    });

    it('sends what failed before', function () {
        // Arrange
        $this->sms->down = true;
        $invoiceId = ($this->issue)();
        $failed = ($this->messages)()[0]->status;
        $this->sms->down = false;

        // Act
        ($this->run)($invoiceId, (int) auth()->id());

        // Assert
        expect([$failed, ($this->messages)()[0]->status])->toBe(['failed', 'sent']);
    });
});

describe('the list of a building', function () {
    it('shows its vendor what was sent, with the contact masked', function () {
        // Arrange
        ($this->issue)();

        // Act
        $response = $this->getJson("{$this->world->url}/customer-messages?sort=created_at");

        // Assert
        $response->assertOk()->assertJsonCount(2, 'data')->assertJson(['data' => [
            ['channel' => 'sms', 'recipient' => '017*****678', 'customer' => 'Occupant of A-1', 'status' => 'sent', 'only_logged' => false],
            ['channel' => 'email', 'recipient' => 'a***@example.test'],
        ]]);
    });

    it('shows the owner of the building nothing of its vendor', function () {
        // Arrange
        ($this->issue)();
        $this->world->signIn('organization.admin', $this->world->ownerId);

        // Act
        $response = $this->getJson("{$this->world->url}/customer-messages");

        // Assert
        $response->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('the contact of a customer', function () {
    it('is given only to the organization that collects the bill', function (string $organization, int $found) {
        // Arrange
        $invoiceId = ($this->issue)();
        $this->world->writeAs('organization.admin', $this->world->{$organization});

        // Act
        $contacts = DB::select('select phone from customer_contact(?, null)', [$invoiceId]);

        // Assert
        expect($contacts)->toHaveCount($found);
    })->with(['its vendor' => ['vendorId', 1], 'the owner of the building' => ['ownerId', 0]]);
});

describe('the database', function () {
    beforeEach(function () {
        $this->settings->__invoke([]);
        $this->invoiceId = ($this->issue)();
        DB::statement('RESET ROLE');
        $this->message = fn (array $with = []) => DB::transaction(fn () => DB::table('notifications')->insert([
            'invoice_id' => $this->invoiceId, 'organization_id' => $this->world->vendorId, 'customer_id' => DB::table('invoices')->where('id', $this->invoiceId)->value('customer_id'),
            'channel' => 'sms', 'event_code' => 'invoice.issued', 'recipient' => '01712345678', 'message' => 'x', ...$with,
        ]));
    });

    it('refuses the same message twice', function () {
        // Arrange
        ($this->message)();

        // Act & Assert
        expect(fn () => ($this->message)())->toThrow(QueryException::class, 'uq_notifications_invoice_event');
    });

    it('refuses a message that is not right', function (Closure $with, string $error) {
        // Act & Assert
        expect(fn () => ($this->message)($with($this)))->toThrow(QueryException::class, $error);
    })->with([
        'to nowhere' => [fn () => ['recipient' => null], 'ck_notifications_about'],
        'to another customer' => [fn ($test) => ['customer_id' => TestRecords::customer($test->world->vendorId)], 'goes to its customer'],
        'from another organization' => [fn ($test) => ['organization_id' => $test->world->ownerId], 'goes to its customer'],
    ]);

    it('refuses a phone that is not a mobile number', function () {
        // Act & Assert
        expect(fn () => DB::transaction(fn () => ($this->customer)(['phone' => '12345'])))->toThrow(QueryException::class, 'ck_customers_phone');
    });
});
