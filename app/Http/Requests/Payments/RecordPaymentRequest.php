<?php

namespace App\Http\Requests\Payments;

use App\Actions\Payments\ManagePayments;
use App\Models\Buildings\Building;
use App\Models\Organizations\Organization;
use App\Models\Payments\PaymentMethod;
use App\Services\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Money received from a customer (payment.record in its building, as the
 * vendor that bills there). Without allocations the oldest bills are settled
 * first; an empty list keeps it all as an advance. With an installation agreement
 * it is for the installments that no bill takes. `repeated` says that the
 * same amount on the same day is another payment.
 *
 * @phpstan-import-type Received from ManagePayments
 */
class RecordPaymentRequest extends FormRequest
{
    private ?Building $managedBuilding = null;

    public function authorize(): bool
    {
        $this->building();

        return true;
    }

    public function building(): Building
    {
        return $this->managedBuilding ??= Building::allowing('recordPayments', (string) $this->route('building'));
    }

    public function vendor(): Organization
    {
        return app(TenantContext::class)->organization() ?? throw new AuthorizationException;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        $amount = ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'];

        return [
            'customer_id' => ['required_without:agreement_id', 'integer'],
            'agreement_id' => ['nullable', 'integer', 'prohibits:customer_id,allocations'],
            'amount' => $amount,
            'method' => ['required', 'string', Rule::in(PaymentMethod::usable()->pluck('code')->all())],
            'reference' => ['nullable', 'string', 'max:180'],
            'received_on' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:500'],
            'allocations' => ['nullable', 'array', 'max:100'],
            'allocations.*.invoice' => ['required', 'string', 'distinct'],
            'allocations.*.amount' => $amount,
            'repeated' => ['nullable', 'boolean'],
        ];
    }

    /** @return Received */
    public function received(): array
    {
        /** @var list<array{invoice: string, amount: string|int|float}>|null $allocations */
        $allocations = $this->validated('allocations');

        return [
            'customer_id' => $this->integer('customer_id'),
            'agreement_id' => $this->filled('agreement_id') ? $this->integer('agreement_id') : null,
            'amount' => $this->money($this->validated('amount')),
            'method' => $this->string('method')->toString(),
            'reference' => $this->string('reference')->trim()->toString() ?: null,
            'received_on' => $this->string('received_on')->toString(),
            'notes' => $this->string('notes')->trim()->toString() ?: null,
            'allocations' => $allocations === null ? null
                : array_map(fn (array $share): array => ['invoice' => $share['invoice'], 'amount' => $this->money($share['amount'])], $allocations),
            'repeated' => $this->boolean('repeated'),
        ];
    }

    /** @return numeric-string */
    private function money(mixed $amount): string
    {
        return bcadd(is_numeric($amount) ? (string) $amount : '0', '0', 2);
    }
}
