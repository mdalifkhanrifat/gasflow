<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageOwnerships;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\EndOwnershipRequest;
use App\Http\Resources\Buildings\OwnershipResource;

/**
 * Ends an open-ended owner of a building on its last day; the next owner is
 * a new row (V7.48).
 */
class OwnershipEndController extends Controller
{
    public function update(EndOwnershipRequest $request, ManageOwnerships $ownerships): OwnershipResource
    {
        return new OwnershipResource($ownerships->end($request->ownership(), $request->string('valid_to')->toString()));
    }
}
