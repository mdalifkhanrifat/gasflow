<?php

namespace App\Http\Middleware;

use App\Services\Lifecycle\DatabaseContext;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs every web/API request in one database transaction with the request
 * context applied (01-final-architecture.md §13.5):
 *
 *     BEGIN; set_config(app.user_id, app.organization_id, ...); ... COMMIT
 *
 * The values are transaction-local, so they end with the request. A request
 * that ends in an exception (also one already rendered into an error response,
 * e.g. a validation error) is rolled back as a whole.
 *
 * Device and location values are added to DatabaseContext by the
 * request-context middleware that run before this one. The organization is
 * resolved inside the transaction by the tenancy middleware that run after it
 * (ResolveOrganizationContext, SetPostgresTenantContext).
 *
 * The user id comes from the session, not from loading the user: under
 * row-level security the user row is only visible once app.user_id is set
 * (D59). A sign-in or sign-out during the request updates it (SyncDatabaseUser).
 */
final class LifecycleContext
{
    public function __construct(
        private readonly DatabaseContext $context,
        private readonly ConnectionInterface $connection,
        private readonly AuthFactory $auth,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->set('user_id', $this->signedInUserId($request));

        $this->connection->beginTransaction();

        try {
            $this->context->apply();
            $response = $next($request);
        } catch (Throwable $exception) {
            $this->connection->rollBack();

            throw $exception;
        }

        // Laravel renders exceptions into responses inside the pipeline.
        if (property_exists($response, 'exception') && $response->exception !== null) {
            $this->connection->rollBack();
        } else {
            $this->connection->commit();
        }

        return $response;
    }

    /**
     * The signed-in user's id without a query: the user already resolved, or
     * the id the session guard keeps in the session.
     */
    private function signedInUserId(Request $request): int|string|null
    {
        $guard = $this->auth->guard();

        if ($guard->hasUser()) {
            $id = $guard->id();
        } elseif ($guard instanceof SessionGuard && $request->hasSession()) {
            $id = $request->session()->get($guard->getName());
        } else {
            $id = null;
        }

        return is_int($id) || is_string($id) ? $id : null;
    }
}
