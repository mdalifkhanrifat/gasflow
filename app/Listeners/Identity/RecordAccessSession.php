<?php

namespace App\Listeners\Identity;

use App\Actions\Identity\EndAccessSession;
use App\Actions\Identity\StartAccessSession;
use App\Models\User;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\RequestContext\Device;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Every sign-in starts an access session and every sign-out ends it (design
 * 04, RecordAccessSession). The session's id stays in the Laravel session for
 * TrackAccessSession, and the rest of this request already runs in it.
 *
 * A sign-in from the remember-me cookie is a new session with the login
 * method "token". The app names its registered device in X-Device-Id.
 */
final class RecordAccessSession
{
    public function __construct(
        private readonly StartAccessSession $start,
        private readonly EndAccessSession $end,
        private readonly DatabaseContext $context,
        private readonly ConnectionInterface $connection,
        private readonly AuthFactory $auth,
        private readonly Request $request,
    ) {}

    public function handle(Login|Logout $event): void
    {
        if (! $event->user instanceof User || ! $this->request->hasSession()) {
            return;
        }

        $sessionId = $event instanceof Login ? $this->started($event, $event->user) : $this->ended($event->user);

        $this->context->set('session_id', $sessionId);

        if ($this->connection->transactionLevel() > 0) {
            $this->context->apply();
        }
    }

    private function started(Login $event, User $user): int
    {
        $guard = $this->auth->guard($event->guard);
        $method = $guard instanceof SessionGuard && $guard->viaRemember() ? 'token' : 'password';

        $device = $this->request->attributes->get(Device::REQUEST_ATTRIBUTE);
        $session = $this->start->handle(
            $user,
            $method,
            $device instanceof Device ? $device : null,
            $this->request->userAgent(),
            $this->deviceUuid(),
            $this->secondFactor(),
        );

        new TrackedAccessSession($session->id, $user->id, $session->started_at->getTimestamp(), $session->user_device_id)
            ->keepIn($this->request->session());
        $this->context->set('device_id', $session->user_device_id);

        return $session->id;
    }

    private function ended(User $user): null
    {
        $tracked = TrackedAccessSession::from($this->request->session());

        if ($tracked !== null) {
            $this->end->handle($user, $tracked->id);
        }

        TrackedAccessSession::forget($this->request->session());
        $this->context->set('device_id', null);

        return null;
    }

    /**
     * The registered device the app names in X-Device-Id, if it is a UUID.
     */
    private function secondFactor(): ?string
    {
        $method = $this->request->attributes->get(RecordSecondFactor::REQUEST_ATTRIBUTE);

        return is_string($method) ? $method : null;
    }

    private function deviceUuid(): ?string
    {
        $header = $this->request->header('X-Device-Id');

        return is_string($header) && Str::isUuid($header) ? $header : null;
    }
}
