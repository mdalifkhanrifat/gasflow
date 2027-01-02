<?php

namespace App\Http\Requests\Organizations;

use App\Enums\Notifications\CustomerEvent;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The defaults of the request's organization (organization.update), apart
 * from its profile.
 */
class UpdateOrganizationSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('organization.update') ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'default_locale' => ['required', 'string', Rule::exists('supported_locales', 'code')->where('is_active', true)],
            'location_tracking_policy' => ['required', 'string', Rule::in(['off', 'optional', 'required'])],
            'customer_messages' => ['sometimes', 'array', 'list'],
            'customer_messages.*' => ['string', 'distinct', Rule::in(CustomerEvent::settings())],
        ];
    }
}
