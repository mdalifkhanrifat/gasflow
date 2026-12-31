<?php

namespace App\Http\Requests\Reconciliation;

use App\Models\Buildings\Building;
use App\Models\Metering\ReadingPeriod;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Accepts the reconciliation of a period, or adjusts or rejects it with a
 * note (reconciliation.review). A building where the user may not do so, or
 * a period not of it, is not found before anything is validated.
 */
class DecideReconciliationRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    private ?ReadingPeriod $period = null;

    public function authorize(): bool
    {
        $this->period();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('reviewReconciliation', (string) $this->route('building'));
    }

    public function period(): ReadingPeriod
    {
        return $this->period ??= $this->building()->readingPeriods()->live()->findOrFail((int) $this->route('period'));
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['accepted', 'adjusted', 'rejected'])],
            'note' => ['required_unless:decision,accepted', 'nullable', 'string', 'max:500'],
        ];
    }
}
