<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageSetupTasks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\UpdateSetupTaskStatusRequest;
use App\Http\Resources\Buildings\SetupTaskResource;

/**
 * Moves a setup task as its transitions allow; completing it stamps the
 * time and the current user (V7.50). Completed and cancelled are final.
 */
class SetupTaskStatusController extends Controller
{
    public function update(UpdateSetupTaskStatusRequest $request, ManageSetupTasks $tasks): SetupTaskResource
    {
        return new SetupTaskResource($tasks->moveTo($request->task(), $request->string('status')->toString()));
    }
}
