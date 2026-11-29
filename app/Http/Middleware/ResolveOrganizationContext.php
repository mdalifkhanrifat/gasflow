<?php

namespace App\Http\Middleware;

use App\Models\Organizations\Organization;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantChoice;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Finds the organization a signed-in user's request works in (design 01
 * §12.4): the one they chose, while they still hold an active membership of
 * it and it is available; otherwise their only such organization; otherwise
 * none (row-level security then shows no tenant rows). Never an id the client
 * sends: a choice is kept in the server session and checked on every request.
 *
 * Runs inside the request's transaction (after LifecycleContext), where
 * app.user_id lets the user read their own memberships.
 */
final class ResolveOrganizationContext
{
    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $userId = $this->database->get('user_id');

        if ($userId !== null && $request->hasSession()) {
            $choice = TenantChoice::from($request->session());
            $organization = $this->resolve((int) $userId, $choice->organizationId);

            $this->tenant->enterOrganization($organization);

            if ($organization?->id !== $choice->organizationId) {
                $choice->inOrganization($organization?->id)->keepIn($request->session());
            }
        }

        return $next($request);
    }

    private function resolve(int $userId, ?int $chosenId): ?Organization
    {
        if ($chosenId !== null) {
            $chosen = Organization::query()->workableBy($userId)->whereKey($chosenId)->first();

            if ($chosen !== null) {
                return $chosen;
            }
        }

        $workable = Organization::query()->workableBy($userId)->limit(2)->get();

        return $workable->count() === 1 ? $workable->first() : null;
    }
}
