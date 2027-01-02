<?php

namespace App\Http\Requests\Portal;

use App\Models\Customers\Customer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The meter number on a bill and the mobile number the customer is registered
 * with, from anyone: both must be right.
 */
class FindBillsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'meter_number' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/^01[3-9][0-9]{8}$/'],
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
