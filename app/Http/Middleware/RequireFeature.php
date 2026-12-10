<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\Entitlements;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * feature:<code>[,<code>…] — the route belongs to a module the context's
 * plan and the license must both include (D73-3): the context building's
 * features, or without a building those of any building the user works in
 * (Entitlements). Otherwise 403 with the reason feature_unavailable and the
 * missing code, so the app can say which plan feature is needed. The
 * database's feature rule still checks every write against its row's building.
 */
final readonly class RequireFeature
{
    public const string REASON = 'feature_unavailable';

    public function __construct(private Entitlements $entitlements) {}

    public function handle(Request $request, Closure $next, string ...$features): Response
    {
        foreach ($features as $feature) {
            if (! $this->entitlements->allows($feature)) {
                return new JsonResponse([
                    'message' => __('subscriptions.feature_unavailable'),
                    'reason' => self::REASON,
                    'feature' => $feature,
                ], Response::HTTP_FORBIDDEN);
            }
        }

        return $next($request);
    }
}
