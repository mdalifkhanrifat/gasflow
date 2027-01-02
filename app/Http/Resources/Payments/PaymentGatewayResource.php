<?php

namespace App\Http\Resources\Payments;

use App\Models\Payments\IntegrationProvider;
use App\Models\Payments\PaymentGateway;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment provider and the organization's account with it, without one
 * yet when it was never saved. Of the secrets only the names.
 *
 * @property IntegrationProvider $resource
 */
class PaymentGatewayResource extends JsonResource
{
    public function __construct(IntegrationProvider $provider, private readonly ?PaymentGateway $gateway)
    {
        parent::__construct($provider);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'provider' => $this->resource->code,
            'name' => $this->resource->display_name,
            'environment' => PaymentGateway::SANDBOX,
            'secrets' => $this->resource->gateway()->secrets(),
            'saved' => $this->gateway !== null,
            'identifier' => $this->gateway?->merchant_identifier,
            'active' => $this->gateway?->status === 'active',
            'updated_at' => $this->gateway?->updated_at->toIso8601String(),
        ];
    }
}
