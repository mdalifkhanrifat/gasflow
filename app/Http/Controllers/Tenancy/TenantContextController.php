<?php

namespace App\Http\Controllers\Tenancy;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenancy\TenantContextResource;
use App\Services\Tenancy\TenantContext;

class TenantContextController extends Controller
{
    /**
     * The organization and building this request works in.
     */
    public function show(TenantContext $tenant): TenantContextResource
    {
        return new TenantContextResource($tenant);
    }
}
