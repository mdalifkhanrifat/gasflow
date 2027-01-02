<?php

namespace App\Http\Requests\Supply;

use App\Actions\Supply\ManageSupplyChanges;
use App\Models\Buildings\Building;
use App\Models\Supply\SupplyChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Other gas in a building from a day on, tomorrow at the latest, with what
 * the meters showed at the start of that day (gas_supply.record in the
 * building's own organization). A vendor is named, by its public id, only
 * when another one takes over. A building where the user may not record is
 * not found before anything is validated.
 *
 * @phpstan-import-type Change from ManageSupplyChanges
 */
class RecordSupplyChangeRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('recordSupplyChanges', (string) $this->route('building'));
    }

    /** @return Change */
    public function details(): array
    {
        /** @var Change */
        return $this->validated();
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'effective_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:'.now($this->building()->timezone)->addDay()->toDateString()],
            'reason' => ['required', Rule::in(SupplyChange::REASONS)],
            'supplier_name' => ['nullable', 'string', 'max:160'],
            'vendor' => ['nullable', 'string', 'max:26'],
            'agreement_reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'readings' => ['required', 'list', 'max:500'],
            'readings.*.meter_id' => ['required', 'integer', 'distinct'],
            'readings.*.reading' => ['required', 'numeric', 'decimal:0,6', 'min:0', 'max:9999999999999'],
        ];
    }
}
