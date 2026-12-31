<?php

namespace App\Actions\Identity;

use App\Models\Identity\AccessSession;
use App\Models\Identity\UserDevice;
use App\Models\User;
use App\Services\Lifecycle\DatabaseContext;
use Illuminate\Support\Facades\Date;

/**
 * Ends the user's open access session when they sign out. Written as that
 * user (V7.28), whatever the request context says at that moment. Their device
 * gets no push messages any more: the next one to use it may be somebody else.
 */
final class EndAccessSession
{
    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(User $user, int $sessionId): void
    {
        $this->context->temporarily(['user_id' => $user->id], function () use ($user, $sessionId): void {
            $session = AccessSession::query()
                ->whereKey($sessionId)
                ->where('user_id', $user->id)
                ->whereNull('ended_at')
                ->first();
            $session?->forceFill(['status' => 'ended', 'ended_at' => Date::now(), 'end_reason' => 'logout'])->save();
            if ($session?->user_device_id !== null) {
                UserDevice::query()->find($session->user_device_id)?->subscribeToPush(null);
            }
        });
    }
}
