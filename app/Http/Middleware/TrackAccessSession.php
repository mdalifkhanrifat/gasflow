<?php

namespace App\Http\Middleware;

use App\Models\Identity\AccessSession;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Lifecycle\DatabaseContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ties each request of a signed-in user to the access session of their
 * sign-in (RecordAccessSession keeps it in the Laravel session): app.session_id
 * and app.device_id for the change stamps and the trail, and last_seen_at at most once a minute
 * for the live user counts (design 04, RequestContext). Runs before
 * LifecycleContext, without a query on most requests.
 */
final class TrackAccessSession
{
    public const int TOUCH_EVERY_SECONDS = 60;

    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tracked = $request->hasSession() ? TrackedAccessSession::from($request->session()) : null;

        if ($tracked !== null) {
            $this->context->merge(['session_id' => $tracked->id, 'device_id' => $tracked->deviceId]);

            $now = Date::now()->getTimestamp();
            if ($now - $tracked->seenAt >= self::TOUCH_EVERY_SECONDS) {
                $this->touch($tracked);
                $tracked->seenAt($now)->keepIn($request->session());
            }
        }

        return $next($request);
    }

    private function touch(TrackedAccessSession $tracked): void
    {
        $this->context->temporarily(['user_id' => $tracked->userId, 'session_id' => $tracked->id], fn () => AccessSession::query()
            ->whereKey($tracked->id)
            ->whereNull('ended_at')
            ->update(['last_seen_at' => Date::now()]));
    }
}
