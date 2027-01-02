<?php

namespace App\Http\Requests\Ledger;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class CloseMonthRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('ledger.close');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['month' => ['required', 'date_format:Y-m']];
    }
}
