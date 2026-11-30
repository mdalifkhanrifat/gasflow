<?php

namespace App\Http\Requests\Tenancy;

use App\Http\Requests\TableRequest;
use App\Models\Tenancy\BuildingAccessGrant;

/**
 * The grants of the request's organization, given or received
 * (building_access.view), searched by the building and the other side's name.
 */
class AccessGrantTableRequest extends TableRequest
{
    protected array $sortable = [
        'partner' => 'partner.name',
        'building' => 'buildings.name',
        'valid_from' => 'building_access_grants.valid_from',
        'created_at' => 'building_access_grants.created_at',
    ];

    protected ?string $defaultSort = '-valid_from';

    protected array $filterable = [
        'status' => 'building_access_grants.status',
        'access_role' => 'building_access_grants.access_role',
    ];

    protected array $searchable = ['partner.name', 'buildings.name'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', BuildingAccessGrant::class) ?? false;
    }
}
