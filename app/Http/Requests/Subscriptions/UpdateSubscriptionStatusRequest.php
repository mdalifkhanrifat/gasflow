<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Moves a subscription by hand (D75-2): grace needs its end.
 */
class UpdateSubscriptionStatusRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['active', 'past_due', 'grace', 'cancelled', 'expired'])],
            'grace_ends_at' => ['nullable', 'required_if:status,grace', 'date'],
        ];
    }
}
