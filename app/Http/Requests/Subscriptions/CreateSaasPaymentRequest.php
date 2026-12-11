<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use App\Models\Payments\PaymentMethod;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;

/**
 * Records a payment on a SaaS invoice: its amount, a usable method, an
 * optional provider reference (unique), succeeded (the default, at the
 * given time or now) or pending.
 */
class CreateSaasPaymentRequest extends FormRequest
{
    use ManagesSubscriptions;

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.CreateSaasInvoiceRequest::MAX_AMOUNT],
            'method' => ['required', 'string', Rule::in(PaymentMethod::usable()->pluck('code')->all())],
            'status' => ['nullable', Rule::in(['succeeded', 'pending'])],
            'provider_reference' => ['nullable', 'string', 'max:180', Rule::unique('saas_payments', 'provider_reference')],
            'paid_at' => ['nullable', 'date', 'before_or_equal:now'],
        ];
    }

    public function status(): string
    {
        return $this->string('status')->toString() ?: 'succeeded';
    }

    public function paidAt(): ?CarbonInterface
    {
        return $this->filled('paid_at') ? Date::parse($this->string('paid_at')->toString())->startOfSecond() : null;
    }
}
