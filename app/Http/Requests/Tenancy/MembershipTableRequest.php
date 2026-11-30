<?php

namespace App\Http\Requests\Tenancy;

use App\Http\Requests\TableRequest;
use App\Models\Tenancy\OrganizationMembership;

/**
 * The members of the request's organization (membership.view), searched by
 * their user's name and email.
 */
class MembershipTableRequest extends TableRequest
{
    protected array $sortable = [
        'name' => 'users.name',
        'joined_at' => 'organization_memberships.joined_at',
        'created_at' => 'organization_memberships.created_at',
    ];

    protected ?string $defaultSort = 'name';

    protected array $filterable = ['status' => 'organization_memberships.status'];

    protected array $searchable = ['users.name', 'users.email'];

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', OrganizationMembership::class) ?? false;
    }
}
