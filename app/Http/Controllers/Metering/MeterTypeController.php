<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\ManageMeterTypes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\CreateMeterTypeRequest;
use App\Http\Requests\Metering\UpdateMeterTypeRequest;
use App\Http\Resources\Metering\MeterTypeResource;
use App\Models\Metering\MeterType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MeterTypeController extends Controller
{
    /**
     * The meter type catalogue: the active types for any signed-in user, the
     * switched-off ones too for a catalogue manager (D80).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        return MeterTypeResource::collection(
            MeterType::catalogue($request->user()?->can('platform.catalogue.manage') ?? false)->get(),
        );
    }

    /**
     * A new meter type (platform.catalogue.manage).
     */
    public function store(CreateMeterTypeRequest $request, ManageMeterTypes $types): JsonResponse
    {
        /** @var array{code: string, name: array<string, string|null>, description?: array<string, string|null>} $type */
        $type = $request->validated();
        $created = $types->create($type);

        return (new MeterTypeResource(MeterType::findLive($created->code)))->response()->setStatusCode(201);
    }

    /**
     * The type's name and description (platform.catalogue.manage).
     */
    public function update(UpdateMeterTypeRequest $request, string $meterType, ManageMeterTypes $types): MeterTypeResource
    {
        /** @var array{name: array<string, string|null>, description?: array<string, string|null>} $texts */
        $texts = $request->validated();
        $types->describe(MeterType::findLive($meterType), $texts);

        return new MeterTypeResource(MeterType::findLive($meterType));
    }
}
