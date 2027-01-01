<?php

namespace App\Http\Requests\Billing;

use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * The reading period whose month is to be billed (billing.manage). A building
 * the user may not bill is not found before anything is validated.
 */
class StartBillingRequest extends FormRequest
{
    private ?Building $billedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    public function building(): Building
    {
        return $this->billedBuilding ??= Building::allowing('manageBilling', (string) $this->route('building'));
    }

    /** @throws ValidationException when it is not a period of the building */
    public function period(): ReadingPeriod
    {
        return $this->building()->readingPeriods()->live()->find($this->integer('reading_period_id'))
            ?? throw ValidationException::withMessages(['reading_period_id' => __('validation.exists', ['attribute' => 'reading period id'])]);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['reading_period_id' => ['required', 'integer']];
    }
}
