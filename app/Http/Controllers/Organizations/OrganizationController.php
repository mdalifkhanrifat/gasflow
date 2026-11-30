<?php

namespace App\Http\Controllers\Organizations;

use App\Actions\Organizations\CreateOrganization;
use App\Actions\Organizations\UpdateOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\CreateOrganizationRequest;
use App\Http\Requests\Organizations\OrganizationTableRequest;
use App\Http\Requests\Organizations\UpdateOrganizationRequest;
use App\Http\Resources\Organizations\OrganizationProfileResource;
use App\Models\Organizations\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrganizationController extends Controller
{
    /**
     * The organizations the user created (platform super admin) or works in.
     */
    public function index(OrganizationTableRequest $request): AnonymousResourceCollection
    {
        return OrganizationProfileResource::collection($request->paginate(
            Organization::query()->listedFor((int) $request->user()?->id),
        ));
    }

    /**
     * A new organization and its first admin's invitation (platform super admin).
     */
    public function store(CreateOrganizationRequest $request, CreateOrganization $create): JsonResponse
    {
        $organization = $create->handle(
            $request->safe()->only(['name', 'code', 'organization_type', 'email', 'phone']),
            $request->string('admin_email')->toString(),
            $request->filled('admin_name') ? $request->string('admin_name')->toString() : null,
        );

        return (new OrganizationProfileResource($organization))->response()->setStatusCode(201);
    }

    /**
     * The profile of the request's organization.
     */
    public function update(UpdateOrganizationRequest $request, string $organization, UpdateOrganization $update): OrganizationProfileResource
    {
        return new OrganizationProfileResource($update->handle($organization, $request->validated()));
    }
}
