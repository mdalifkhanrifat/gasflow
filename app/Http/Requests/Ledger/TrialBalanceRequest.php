<?php

namespace App\Http\Requests\Ledger;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class TrialBalanceRequest extends FormRequest
{
    /** Who closes the months reads the books; no other role does yet. */
    public function authorize(): bool
    {
        return Gate::allows('ledger.close');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['month' => ['nullable', 'date_format:Y-m']];
    }
}
