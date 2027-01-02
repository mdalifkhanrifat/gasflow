<?php

namespace App\Jobs\Notifications;

use App\Actions\Notifications\DeliverCustomerMessage;
use App\Enums\Notifications\CustomerEvent;
use App\Enums\Notifications\MessageChannel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One message to one customer about a bill or a payment. The queue holds ids
 * only; the text and where it goes are looked up when it runs. Running twice
 * sends once.
 */
final class SendCustomerMessage implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  int  $recordId  the invoice or payment the event is about
     * @param  int|null  $actorId  who issued or recorded it; nobody for a reminder
     */
    public function __construct(
        public readonly CustomerEvent $event,
        public readonly MessageChannel $channel,
        public readonly int $recordId,
        public readonly int $organizationId,
        public readonly ?int $actorId,
    ) {}

    /** @return list<int> seconds before the second and the third try */
    public function backoff(): array
    {
        return [60, 600];
    }

    public function handle(DeliverCustomerMessage $deliver): void
    {
        $deliver->handle($this->event, $this->channel, $this->recordId, $this->organizationId, $this->actorId);
    }
}
