<?php

namespace App\Http\Requests\Tariffs;

use App\Actions\Tariffs\ManageTariffs;
use App\Models\Buildings\Building;
use App\Models\Metering\Meter;
use App\Models\Tariffs\TariffVersion;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A gas rate, new or a changed draft (tariff.manage). A building the user's
 * organization does not bill, or a rate that is not its own, is not found
 * before anything is validated. The unit is one the meters measure in: any
 * other could never price a reading.
 *
 * @phpstan-import-type Rate from ManageTariffs
 */
class SaveTariffRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?TariffVersion $tariff = null;

    public function authorize(): bool
    {
        $this->route('tariff') === null ? $this->building() : $this->tariff();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('manageTariffs', (string) $this->route('building'));
    }

    public function tariff(): TariffVersion
    {
        return $this->tariff ??= $this->building()->tariffVersions()
            ->ofVendor(app(TenantContext::class)->organization()?->id)->findOrFail((int) $this->route('tariff'));
    }

    /** @return Rate */
    public function details(): array
    {
        /** @var Rate */
        return $this->validated();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:150'],
            'unit' => ['required', Rule::in(Meter::UNITS)],
            'rate' => ['required', 'numeric', 'decimal:0,4', 'gt:0', 'max:999999.9999'],
            'effective_from' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before:2100-01-01'],
            'approval_reference' => ['nullable', 'string', 'max:150'],
        ];
    }
}
