<?php

namespace App\Http\Controllers\Buildings;

use App\Actions\Buildings\ManageOwnerships;
use App\Http\Controllers\Controller;
use App\Http\Requests\Buildings\SaveOwnershipRequest;
use App\Http\Resources\Buildings\OwnershipResource;
use App\Models\Buildings\Building;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The owners of one building over time, newest first, and whether the user
 * writes them (meta.manages). A building the user may not read (or, for a
 * write, not manage) is not found.
 */
class OwnershipController extends Controller
{
    public function index(string $building): AnonymousResourceCollection
    {
        $record = Building::allowing('viewOwnership', $building);

        return OwnershipResource::collection($record->ownerships()->live()->orderByDesc('valid_from')->orderByDesc('id')->get())
            ->additional(['meta' => ['manages' => Gate::allows('manageOwnership', $record)]]);
    }

    public function store(SaveOwnershipRequest $request, ManageOwnerships $ownerships): JsonResponse
    {
        return (new OwnershipResource($ownerships->create($request->building(), $request->validated())))->response()->setStatusCode(201);
    }

    /**
     * Corrects the owner's name and phone.
     */
    public function update(SaveOwnershipRequest $request, string $building, int $ownership, ManageOwnerships $ownerships): OwnershipResource
    {
        /** @var array{owner_name: string, contact_phone?: string|null} $details */
        $details = $request->validated();

        return new OwnershipResource($ownerships->correct($request->building()->ownerships()->findOrFail($ownership), $details));
    }
}
