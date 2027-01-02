<?php

namespace App\Http\Requests\Customers;

use App\Enums\I18n\Locale;
use App\Models\Customers\Customer;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A customer's details, new or changed (customer.manage). The code is unique
 * in the organization, deleted customers included: a restored one needs it
 * back.
 */
class SaveCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', Customer::class) ?? false;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContext $tenant): array
    {
        return [
            'customer_code' => [
                'required', 'string', 'max:80', 'regex:/^[A-Z0-9][A-Z0-9-]*$/',
                Rule::unique('customers', 'customer_code')
                    ->where('tenant_organization_id', $tenant->organization()?->id)
                    ->ignore($this->route('customer'), 'public_id'),
            ],
            'full_name' => ['required', 'string', 'max:180'],
            'phone' => ['nullable', 'string', 'regex:/^01[3-9][0-9]{8}$/'],
            'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:1000'],
            'preferred_locale' => ['required', Rule::enum(Locale::class)],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['phone.regex' => __('customers.phone_format')];
    }

    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        if (is_string($phone)) {
            $this->merge(['phone' => Customer::mobileNumber($phone)]);
        }
    }
}
