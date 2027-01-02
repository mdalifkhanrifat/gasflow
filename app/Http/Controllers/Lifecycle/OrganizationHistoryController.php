<?php

namespace App\Http\Controllers\Lifecycle;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\OrganizationHistoryRequest;
use App\Http\Resources\Lifecycle\OrganizationHistoryEntryResource;
use App\Services\Lifecycle\History\OrganizationHistory;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizationHistoryController extends Controller
{
    /**
     * What changed in the organization, the latest first (audit.view).
     */
    public function index(OrganizationHistoryRequest $request, TenantContext $tenant, OrganizationHistory $history): AnonymousResourceCollection
    {
        $organization = $tenant->organization() ?? throw new AuthorizationException;
        $page = $history->of($organization->id, $request->filters(), 'Asia/Dhaka', $request->string('cursor')->toString() ?: null);

        return OrganizationHistoryEntryResource::collection($page['entries'])->additional(['meta' => [
            'next_cursor' => $page['next_cursor'],
            'areas' => array_keys(OrganizationHistory::AREAS),
            'people' => $history->people($organization->id),
        ]]);
    }
}
