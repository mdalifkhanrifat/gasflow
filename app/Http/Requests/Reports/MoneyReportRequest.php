<?php

namespace App\Http\Requests\Reports;

use App\Services\Authorization\Permissions;
use App\Services\Reports\MoneyReports;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A money report of the request's organization, for who reads the billing of
 * any of its buildings; of all those buildings, or of one of them.
 *
 * @phpstan-import-type ReportBuilding from MoneyReports
 */
class MoneyReportRequest extends FormRequest
{
    public function authorize(TenantContext $tenant, Permissions $permissions): bool
    {
        return $tenant->organization() !== null && $permissions->holdsInAnyBuilding('billing.view');
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
            'account' => ['nullable', Rule::in(MoneyReports::MONEY)],
            'building' => ['nullable', 'string', 'max:26'],
        ];
    }

    /**
     * The ids of the chosen one of these buildings, or of all: 404 for
     * another one.
     *
     * @param  list<ReportBuilding>  $buildings
     * @return list<int>
     */
    public function chosen(array $buildings): array
    {
        $wanted = $this->string('building')->toString();
        $ids = array_column($wanted === '' ? $buildings : array_filter($buildings, fn (object $building): bool => $building->public_id === $wanted), 'id');
        abort_if($wanted !== '' && $ids === [], 404);

        return $ids;
    }

    /**
     * The buildings to choose from.
     *
     * @param  list<ReportBuilding>  $buildings
     * @return list<array{id: string, name: string|null}>
     */
    public static function choices(array $buildings): array
    {
        $choices = [];
        foreach ($buildings as $building) {
            if ($building->public_id !== null) {
                $choices[] = ['id' => $building->public_id, 'name' => $building->name];
            }
        }

        return $choices;
    }
}
