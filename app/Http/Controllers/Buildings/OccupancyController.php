<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageOccupancies;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\PlaceOccupancyRequest;
use App\Http\Resources\Buildings\OccupancyResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Who lives in one flat over time, newest first, with the days it stood
 * empty (meta.vacancies), the flat itself (meta.flat) and whether the user
 * writes it (meta.manages). A building the user may not read (or, for a
 * write, not manage), or a flat not live in it, is not found.
 */
class OccupancyController extends Controller
{
    public function index(string $building, int $flat, ManageOccupancies $occupancies): AnonymousResourceCollection
    {
        $record = Building::allowing('viewOccupancy', $building);
        $flatRecord = $record->flats()->live()->findOrFail($flat);

        return OccupancyResource::collection($flatRecord->occupancies()->getQuery()->live()->withCustomer()->with('openHandover.placement.meter')
            ->orderByDesc('valid_from')->orderByDesc('flat_occupancies.id')->get())
            ->additional(['meta' => [
                'flat' => ['id' => $flatRecord->id, 'code' => $flatRecord->code],
                'manages' => Gate::allows('manageOccupancy', $record),
                'vacancies' => $occupancies->vacancies($flatRecord),
            ]]);
    }

    public function store(PlaceOccupancyRequest $request, ManageOccupancies $occupancies): JsonResponse
    {
        /** @var array{customer: string, occupancy_type: string, valid_from: string, valid_to?: string|null, is_primary_contact?: bool} $details */
        $details = $request->validated();

        return (new OccupancyResource($occupancies->place($request->flat(), $details)))->response()->setStatusCode(201);
    }
}
