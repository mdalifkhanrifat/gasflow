<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageVendorAssignments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\CloseVendorAssignmentRequest;
use App\Http\Resources\Buildings\VendorAssignmentResource;

/**
 * Ends a gas vendor assignment, or cancels one entered by mistake; both are
 * final (V7.48).
 */
class VendorAssignmentStatusController extends Controller
{
    public function update(CloseVendorAssignmentRequest $request, ManageVendorAssignments $assignments): VendorAssignmentResource
    {
        /** @var 'ended'|'cancelled' $status */
        $status = $request->string('status')->toString();

        return new VendorAssignmentResource($assignments->close($request->assignment(), $status, $request->input('valid_to')));
    }
}
