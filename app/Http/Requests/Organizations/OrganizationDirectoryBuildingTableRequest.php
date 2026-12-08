<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\TableRequest;

/**
 * The buildings one organization owns, in the platform's organization
 * directory (platform.organization_directory, D73-4): searched by name, code
 * and city, filtered by the building's or its subscription's status.
 */
class OrganizationDirectoryBuildingTableRequest extends TableRequest
{
    protected array $sortable = ['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'];

    protected ?string $defaultSort = 'name';

    protected array $filterable = ['status' => 'status', 'subscription_status' => 'subscription_status'];

    protected array $searchable = ['name', 'code', 'city'];

    public function authorize(): bool
    {
        return $this->user()?->can('platform.organization_directory') ?? false;
    }
}
