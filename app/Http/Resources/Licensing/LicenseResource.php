<?php

namespace App\Http\Resources\Licensing;

use App\Services\Licensing\License;
use App\Services\Licensing\LicenseCheck;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Whether this installation may work, and what its license says. Without a
 * license signed by the owner only the status, the site and the usage.
 *
 * @property LicenseCheck $resource
 */
class LicenseResource extends JsonResource
{
    /**
     * @param  array<value-of<License::LIMITS>, int>  $usage
     */
    public function __construct(LicenseCheck $check, private readonly array $usage, private readonly ?string $site)
    {
        parent::__construct($check);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $license = $this->resource->license;

        return [
            'status' => $this->resource->status->value,
            'works' => $this->resource->status->allowsOperation(),
            'site' => $this->site,
            'usage' => array_map(fn (string $kind): array => [
                'kind' => $kind, 'used' => $this->usage[$kind], 'limit' => $license?->limit($kind),
            ], License::LIMITS),
            'license' => $license === null ? null : [
                'number' => $license->licenseNo,
                'licensee' => $license->licensee,
                'edition' => $license->edition->value,
                'domains' => $license->domains,
                'valid_from' => $license->validFrom->toDateString(),
                'valid_until' => $license->validUntil->toDateString(),
                'works_until' => $license->validUntil->addDays($license->offlineGraceDays)->toDateString(),
                'features' => array_keys(array_filter($license->features)),
            ],
        ];
    }
}
