<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Whether a running subscription ends with its period (or trial).
 */
class UpdateSubscriptionRenewalRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['cancel_at_period_end' => ['required', 'boolean']];
    }
}
