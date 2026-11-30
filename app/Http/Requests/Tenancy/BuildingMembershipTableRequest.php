<?php

namespace App\Http\Requests\Tenancy;

use App\Http\Requests\TableRequest;
use App\Models\Tenancy\BuildingMembership;

/**
 * Where the request's organization's own people work (building_membership.view):
 * searched by name, email and building, filtered by building and status.
 */
class BuildingMembershipTableRequest extends TableRequest
{
    protected array $sortable = [
        'name' => 'users.name',
        'building' => 'buildings.name',
        'valid_from' => 'building_memberships.valid_from',
    ];

    protected ?string $defaultSort = 'building';

    protected array $filterable = [
        'status' => 'building_memberships.status',
        'building' => 'buildings.public_id',
    ];

    protected array $searchable = ['users.name', 'users.email', 'buildings.name'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', BuildingMembership::class) ?? false;
    }
}
