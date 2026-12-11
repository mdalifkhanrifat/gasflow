<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Decides a pending SaaS payment or refunds a succeeded one (with a reason).
 */
class UpdateSaasPaymentStatusRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['succeeded', 'failed', 'refunded'])],
            'reason' => ['nullable', 'required_if:status,refunded', 'string', 'max:500'],
        ];
    }
}
