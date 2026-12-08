<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\TableRequest;

/**
 * The platform's organization directory (platform.organization_directory,
 * D73-4): every organization, searched by name and code, filtered by status
 * and type, sorted by name, code, creation, members or buildings.
 */
class OrganizationDirectoryTableRequest extends TableRequest
{
    protected array $sortable = [
        'name' => 'name',
        'code' => 'code',
        'created_at' => 'created_at',
        'member_count' => 'member_count',
        'building_count' => 'building_count',
    ];

    protected ?string $defaultSort = 'name';

    protected array $filterable = ['status' => 'status', 'organization_type' => 'organization_type'];

    protected array $searchable = ['name', 'code'];

    public function authorize(): bool
    {
        return $this->user()?->can('platform.organization_directory') ?? false;
    }
}
