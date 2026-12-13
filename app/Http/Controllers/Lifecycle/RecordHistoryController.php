<?php

namespace App\Http\Controllers\Lifecycle;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lifecycle\RecordHistoryRequest;
use App\Http\Resources\Lifecycle\HistoryEntryResource;
use App\Services\Lifecycle\History\RecordHistory;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class RecordHistoryController extends Controller
{
    /**
     * The changes of one record, oldest first (D78-3).
     */
    public function index(RecordHistoryRequest $request, RecordHistory $history): AnonymousResourceCollection
    {
        $record = $request->record();

        return HistoryEntryResource::collection($history->of(
            $record->getTable(),
            (string) $record->getKey(),
            $request->integer('per_page', 25),
            $request->integer('page', 1),
        ));
    }
}
