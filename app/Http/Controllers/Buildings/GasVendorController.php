<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageVendorAssignments;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The active gas vendors a building can be assigned to, by name: public id
 * and name only (gas_vendor_directory(), V7.48), for a holder of
 * ownership.manage.
 */
class GasVendorController extends Controller
{
    public function index(ManageVendorAssignments $assignments): JsonResponse
    {
        Gate::authorize('ownership.manage');

        return response()->json(['data' => $assignments->directory()]);
    }
}
