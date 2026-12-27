<?php

namespace App\Actions\Metering;

use App\Actions\Attachments\StoreAttachment;
use App\Models\Attachments\Attachment;
use App\Models\Buildings\Building;
use App\Models\Metering\MeterReading;
use App\Models\Metering\ReadingPeriod;
use App\Services\Attachments\PhotoConverter;
use Illuminate\Validation\ValidationException;

/**
 * Puts a photo on a reading, or another in its place, until the reading is
 * decided and while its period is collecting (owner, 2026-12-27). A photo
 * that was replaced is kept. The database checks the reading's status and
 * that both are of the same building (V7.57); the period only this class.
 */
final class AttachReadingPhoto
{
    public function __construct(private readonly PhotoConverter $photos, private readonly StoreAttachment $attachments) {}

    /**
     * The photo the reading already has changes nothing, so it can be sent
     * again after a lost answer.
     *
     * @throws ValidationException when the photo cannot be opened, or the reading or its period takes none
     */
    public function attach(Building $building, ReadingPeriod $period, MeterReading $reading, string $path): MeterReading
    {
        $jpeg = $this->photos->toJpeg($path)
            ?? throw ValidationException::withMessages(['photo' => __('metering.reading_photo_unreadable', [
                'megapixels' => intdiv(config()->integer('attachments.photo.max_pixels'), 1_000_000),
            ])]);
        if ($reading->photo?->sha256 === hash('sha256', $jpeg)) {
            return $reading;
        }

        return $this->attachments->store($building, $jpeg, 'image/jpeg', 'jpg', function (Attachment $photo) use ($building, $period, $reading): MeterReading {
            // Locked in the order of SubmitReadings: the period, then the reading.
            $period = $building->readingPeriods()->live()->sharedLock()->findOrFail($period->id);
            $reading = $period->readings()->live()->lockForUpdate()->findOrFail($reading->id);
            if ($period->status !== 'collecting') {
                throw ValidationException::withMessages(['period' => __('metering.reading_period_not_collecting')]);
            }
            if (! in_array($reading->status, MeterReading::UNDECIDED, true)) {
                throw ValidationException::withMessages(['photo' => __('metering.reading_photo_fixed')]);
            }
            $reading->forceFill(['evidence_attachment_id' => $photo->id])->save();

            return $reading;
        });
    }
}
