<?php

namespace App\Http\Middleware;

use App\Models\Identity\AccessSession;
use App\Services\Identity\TrackedAccessSession;
use App\Services\Lifecycle\DatabaseContext;
use App\Services\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puts the resolved organization into PostgreSQL for the rest of the request
 * (app.organization_id, transaction-local), so row-level security and the
 * triggers see the same tenant as the app. When a signed-in user's
 * organization changes, their access session moves with it: the organization
 * sees who works in it and from where (V7.28).
 */
final class SetPostgresTenantContext
{
    public function __construct(
        private readonly DatabaseContext $database,
        private readonly TenantContext $tenant,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->database->get('user_id') !== null) {
            $organizationId = $this->tenant->organization()?->id;

            $this->database->put('organization_id', $organizationId);
            $this->moveAccessSession($request, $organizationId);
        }

        return $next($request);
    }

    private function moveAccessSession(Request $request, ?int $organizationId): void
    {
        $tracked = $request->hasSession() ? TrackedAccessSession::from($request->session()) : null;

        if ($tracked === null || $tracked->organizationId === $organizationId) {
            return;
        }

        AccessSession::query()
            ->whereKey($tracked->id)
            ->whereNull('ended_at')
            ->update(['organization_id' => $organizationId]);

        $tracked->inOrganization($organizationId)->keepIn($request->session());
    }
}
