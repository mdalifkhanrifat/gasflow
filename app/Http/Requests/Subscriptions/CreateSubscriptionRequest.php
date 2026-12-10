<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use App\Models\Subscriptions\SubscriptionBuilding;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Subscribes a building (its public id) to an offered plan version, as a
 * trial when the version has trial days unless skip_trial.
 */
class CreateSubscriptionRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'building' => ['required', 'string', 'max:26'],
            'plan_version_id' => ['required', 'integer'],
            'skip_trial' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function building(): SubscriptionBuilding
    {
        return SubscriptionBuilding::findByPublicId($this->string('building')->toString())
            ?? throw ValidationException::withMessages(['building' => __('subscriptions.subscription_building_unknown')]);
    }
}
