<?php

namespace App\Jobs\Notifications;

use App\Actions\Notifications\DeliverPush;
use App\Enums\Notifications\PushEvent;
use App\Exceptions\Notifications\PushServiceUnavailable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One message to one user. The queue holds ids and dates only; the text and
 * where it goes are looked up when it runs. Running twice sends once.
 */
final class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * @param  array<string, string>  $days
     */
    public function __construct(
        public readonly int $userId,
        public readonly int $organizationId,
        public readonly int $buildingId,
        public readonly PushEvent $event,
        public readonly string $about,
        public readonly array $days = [],
    ) {}

    /** @return list<int> seconds before the second and the third try */
    public function backoff(): array
    {
        return [60, 600];
    }

    public function handle(DeliverPush $deliver): void
    {
        if (! $deliver->handle($this->userId, $this->organizationId, $this->buildingId, $this->event, $this->about, $this->days)) {
            throw new PushServiceUnavailable;
        }
    }
}
