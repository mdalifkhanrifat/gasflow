<?php

namespace App\Http\Controllers\Lifecycle;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\RestoreHiddenRecordRequest;
use App\Services\Lifecycle\RecycleBin\RestoreHiddenRecord;
use Illuminate\Http\Response;

class HiddenRecordRestoreController extends Controller
{
    /**
     * Brings a hidden row back with a reason (D78). A row the caller cannot
     * see is 404; a refusal of the table's own rules is 422.
     */
    public function store(RestoreHiddenRecordRequest $request, RestoreHiddenRecord $restore): Response
    {
        $restore->handle($request->entity(), (string) $request->route('recordKey'), $request->string('reason')->toString());

        return response()->noContent();
    }
}
