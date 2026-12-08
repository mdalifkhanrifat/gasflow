<?php

namespace App\Http\Middleware;

use App\Models\Identity\AccessSession;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Lifecycle\DatabaseContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ties each request of a signed-in user to the access session of their
 * sign-in (RecordAccessSession keeps it in the Laravel session): app.session_id
 * and app.device_id for the change stamps and the trail, and last_seen_at at most once a minute
 * for the live user counts (design 04, RequestContext). An access session
 * that is no longer open (revoked from the Profile page, ended by a
 * two-factor reset) signs its request out at once (V7.32, D65-5): one
 * primary-key read per request, as the user. Runs before LifecycleContext.
 */
final class TrackAccessSession
{
    public const int TOUCH_EVERY_SECONDS = 60;

    public function __construct(private readonly DatabaseContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tracked = $request->hasSession() ? TrackedAccessSession::from($request->session()) : null;

        if ($tracked !== null && ! $this->isOpen($tracked)) {
            // Only this device: the user's remember-me token stays, so their other
            // devices stay signed in (an idle session that expired, D74). The
            // session is invalidated before LifecycleContext reads the user, so no
            // Logout listener is needed here.
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $next($request);
        }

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

    private function isOpen(TrackedAccessSession $tracked): bool
    {
        return $this->context->temporarily(['user_id' => $tracked->userId], fn (): bool => AccessSession::query()
            ->whereKey($tracked->id)
            ->whereNull('ended_at')
            ->exists());
    }

    private function touch(TrackedAccessSession $tracked): void
    {
        $this->context->temporarily(['user_id' => $tracked->userId, 'session_id' => $tracked->id], fn () => AccessSession::query()
            ->whereKey($tracked->id)
            ->whereNull('ended_at')
            ->update(['last_seen_at' => Date::now()]));
    }
}
