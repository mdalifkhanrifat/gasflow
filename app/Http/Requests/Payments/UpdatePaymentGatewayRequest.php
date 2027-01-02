<?php

namespace App\Http\Requests\Payments;

use App\Enums\Payments\GatewayProvider;
use App\Models\Payments\PaymentGateway;
use App\Services\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * An organization's account with a payment provider. Its secrets are asked
 * for the first time and whenever it becomes another account: those of the
 * old one would not fit.
 */
class UpdatePaymentGatewayRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('payment_gateway.manage');
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(TenantContext $tenant): array
    {
        /** @var GatewayProvider $provider */
        $provider = $this->route('provider');
        $organization = $tenant->organization();
        $saved = $organization === null ? null : PaymentGateway::accountOf($organization->id, $provider);
        $needed = $saved === null || $saved->merchant_identifier !== $this->input('identifier');

        $rules = [
            'identifier' => ['required', 'string', 'max:100'],
            'active' => ['required', 'boolean'],
            'secrets' => [Rule::requiredIf($needed), 'nullable', 'array:'.implode(',', $provider->secrets())],
        ];
        foreach ($provider->secrets() as $secret) {
            $rules["secrets.{$secret}"] = [Rule::requiredIf($needed), 'nullable', 'string', 'max:500'];
        }

        return $rules;
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['identifier.required' => __('billing.gateway_needed'), 'secrets.*.required' => __('billing.gateway_needed')];
    }
}
