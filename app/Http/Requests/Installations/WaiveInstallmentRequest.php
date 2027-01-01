<?php

namespace App\Http\Requests\Installations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Forgoes an installment (billing.manage in its building, checked by the
 * controller); ManageInstallationAgreements asks for installation.waive.
 */
class WaiveInstallmentRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            // Every other step is a bill's or a payment's.
            'status' => ['required', Rule::in(['waived'])],
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
