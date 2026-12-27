<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageReadingPeriods;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\OpenReadingPeriodRequest;
use App\Http\Requests\Metering\ReadingPeriodTableRequest;
use App\Http\Resources\Metering\ReadingPeriodResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The reading periods of one building, newest first, and whether the user
 * writes them (meta.manages); one period also with how far its reading is
 * (meta.meters).
 */
class ReadingPeriodController extends Controller
{
    public function index(ReadingPeriodTableRequest $request, string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewReadings', $building);

        return ReadingPeriodResource::collection($request->paginate($record->readingPeriods()->getQuery()->live()))
            ->additional(['meta' => ['manages' => Gate::allows('manageReadingPeriods', $record)]]);
    }

    public function show(string $building, int $period): ReadingPeriodResource
    {
        $record = Building::allowing('viewReadings', $building);
        $found = $record->readingPeriods()->live()->findOrFail($period);

        return (new ReadingPeriodResource($found))
            ->additional(['meta' => ['manages' => Gate::allows('manageReadingPeriods', $record), 'meters' => $found->progress()]]);
    }

    public function store(OpenReadingPeriodRequest $request, ManageReadingPeriods $periods): JsonResponse
    {
        /** @var array{starts_on?: string|null, ends_on?: string|null} $details */
        $details = $request->validated();

        return (new ReadingPeriodResource($periods->open($request->building(), $details)))->response()->setStatusCode(201);
    }
}
