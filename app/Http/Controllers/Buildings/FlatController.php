<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageFlats;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\FlatTableRequest;
use App\Http\Requests\Buildings\SaveFlatRequest;
use App\Http\Resources\Buildings\FlatResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * The flats of one building. A building, or a flat in it, that the user may
 * not read (or, for a write, not manage) is not found.
 */
class FlatController extends Controller
{
    public function index(FlatTableRequest $request, string $building): AnonymousResourceCollection
    {
        return FlatResource::collection($request->paginate(Building::allowing('viewFlats', $building)->flats()->getQuery()->live()));
    }

    public function store(SaveFlatRequest $request, ManageFlats $flats): JsonResponse
    {
        return (new FlatResource($flats->create($request->building(), $request->validated())))->response()->setStatusCode(201);
    }

    public function update(SaveFlatRequest $request, string $building, int $flat, ManageFlats $flats): FlatResource
    {
        return new FlatResource($flats->update($request->building()->flats()->live()->findOrFail($flat), $request->validated()));
    }

    /**
     * Hides the flat, into the recycle bin.
     */
    public function destroy(string $building, int $flat, ManageFlats $flats): Response
    {
        $flats->delete(Building::allowing('manageFlats', $building)->flats()->live()->findOrFail($flat));

        return response()->noContent();
    }
}
