<?php

namespace App\Http\Requests\Organizations;

use App\Http\Requests\TableRequest;

/**
 * The organizations list: the platform super admin's own organizations and
 * those the user works in.
 */
class OrganizationTableRequest extends TableRequest
{
    protected array $sortable = ['name' => 'name', 'code' => 'code', 'created_at' => 'created_at'];

    protected ?string $defaultSort = 'name';

    protected array $filterable = ['status' => 'status', 'organization_type' => 'organization_type'];

    protected array $searchable = ['name', 'code', 'email'];

    public function authorize(): bool
    {
        return $this->user() !== null;
    }
}
