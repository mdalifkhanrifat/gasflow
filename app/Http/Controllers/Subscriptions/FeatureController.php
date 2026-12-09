<?php

namespace App\Http\Controllers\Subscriptions;

use App\Http\Controllers\Controller;
use App\Http\Resources\Subscriptions\FeatureResource;
use App\Models\Subscriptions\FeatureCatalogEntry;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class FeatureController extends Controller
{
    /**
     * The features a plan can sell, by module, for any signed-in user.
     */
    public function index(): AnonymousResourceCollection
    {
        return FeatureResource::collection(
            FeatureCatalogEntry::query()->live()->orderBy('module_code')->orderBy('feature_code')->get(),
        );
    }
}
