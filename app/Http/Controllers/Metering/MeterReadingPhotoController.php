<?php

namespace App\Http\Controllers\Metering;

use App\Actions\Metering\AttachReadingPhoto;
use App\Http\Controllers\Controller;
use App\Http\Requests\Metering\StoreReadingPhotoRequest;
use App\Http\Resources\Metering\MeterReadingResource;
use App\Models\Buildings\Building;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The photo of a reading, one at most.
 */
class MeterReadingPhotoController extends Controller
{
    /**
     * The file itself. A browser may keep it but asks again every time, as
     * the photo can be replaced and the right to see it can end.
     */
    public function show(Request $request, string $building, int $period, int $reading): StreamedResponse
    {
        $photo = Building::allowing('viewReadings', $building)->readingPeriods()->live()->findOrFail($period)
            ->readings()->live()->findOrFail($reading)
            ->photo()->firstOrFail();
        $disk = Storage::disk($photo->storage_disk);
        abort_unless($disk->exists($photo->object_key), 404);

        $response = $disk->response($photo->object_key, "reading-{$reading}.jpg", ['Content-Type' => $photo->mime_type, 'Cache-Control' => 'private, no-cache']);
        $response->setEtag($photo->sha256);
        $response->isNotModified($request);

        return $response;
    }

    /**
     * Adds the photo, or replaces the one there; the answer is the reading.
     */
    public function store(StoreReadingPhotoRequest $request, AttachReadingPhoto $photos): MeterReadingResource
    {
        /** @var UploadedFile $photo */
        $photo = $request->validated('photo');

        return new MeterReadingResource($photos->attach($request->building(), $request->period(), $request->reading(), $photo->getPathname())->loadDetail());
    }
}
