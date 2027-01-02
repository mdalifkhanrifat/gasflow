<?php

namespace App\Http\Requests\Lifecycle;

use App\Services\Lifecycle\History\OrganizationHistory;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The history of the request's organization, for who holds audit.view: its
 * admins, not the building roles (Phase 11, decision 3).
 *
 * @phpstan-import-type Filters from OrganizationHistory
 */
class OrganizationHistoryRequest extends FormRequest
{
    public function authorize(TenantContext $tenant): bool
    {
        return $tenant->organization() !== null && ($this->user()?->can('audit.view') ?? false);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'area' => ['nullable', Rule::in(array_keys(OrganizationHistory::AREAS))],
            'person' => ['nullable', 'string', 'max:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'cursor' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return Filters */
    public function filters(): array
    {
        /** @var Filters $filters */
        $filters = $this->safe(['area', 'person', 'from', 'to']);

        return $filters;
    }
}
