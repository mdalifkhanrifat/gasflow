<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Voids a SaaS invoice (with a reason) or marks it overdue by hand; paid
 * and partly paid follow its payments.
 */
class UpdateSaasInvoiceStatusRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['void', 'overdue'])],
            'reason' => ['nullable', 'required_if:status,void', 'string', 'max:500'],
        ];
    }
}
