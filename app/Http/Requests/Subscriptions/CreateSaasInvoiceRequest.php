<?php

namespace App\Http\Requests\Subscriptions;

use App\Http\Requests\Concerns\ManagesSubscriptions;
use App\Models\Subscriptions\BuildingSubscription;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Issues a SaaS invoice to a running subscription: its amounts and, when
 * given, the day it is due (today or later).
 */
class CreateSaasInvoiceRequest extends FormRequest
{
    use ManagesSubscriptions;

    public const string MAX_AMOUNT = '999999999999.99';

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'subscription_id' => ['required', 'integer'],
            'subtotal' => ['required', 'decimal:0,2', 'min:0', 'max:'.self::MAX_AMOUNT],
            'tax_total' => ['nullable', 'decimal:0,2', 'min:0', 'max:'.self::MAX_AMOUNT],
            'due_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function subscription(): BuildingSubscription
    {
        return BuildingSubscription::query()->live()->find($this->integer('subscription_id'))
            ?? throw ValidationException::withMessages(['subscription_id' => __('subscriptions.invoice_subscription_unknown')]);
    }
}
