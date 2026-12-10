<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Moves a running subscription to another offered plan version now (D75-3).
 */
class ChangeSubscriptionPlanRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return ['plan_version_id' => ['required', 'integer']];
    }
}
