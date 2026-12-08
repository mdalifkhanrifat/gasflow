<?php

namespace App\Http\Controllers\Identity;

use App\Http\Controllers\Controller;
use App\Http\Requests\Identity\ActiveSessionTableRequest;
use App\Http\Resources\Identity\ActiveSessionResource;
use App\Models\Identity\AccessSession;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ActiveSessionController extends Controller
{
    /**
     * The open access sessions of the request's organization (Active users
     * page, D73-5), with their users. Scoped by the application, not only by
     * row-level security.
     */
    public function index(ActiveSessionTableRequest $request, TenantContext $tenant): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;

        return ActiveSessionResource::collection($request->paginate(
            AccessSession::query()
                ->select('access_sessions.*')
                ->join('users', 'users.id', '=', 'access_sessions.user_id')
                ->where('access_sessions.organization_id', $organization->id)
                ->whereNull('access_sessions.ended_at')
                ->with('user'),
        ));
    }
}
