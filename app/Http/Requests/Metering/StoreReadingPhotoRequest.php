<?php

namespace App\Http\Requests\Metering;

use App\Http\Requests\Concerns\WorksOnReadings;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Puts a photo on a reading (reading.submit), sent as multipart/form-data.
 */
class StoreReadingPhotoRequest extends FormRequest
{
    use WorksOnReadings;

    protected function ability(): string
    {
        return 'submitReadings';
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['photo' => [
            'bail', 'required', 'file',
            'mimetypes:'.implode(',', config()->array('attachments.photo.mime_types')),
            'max:'.config()->integer('attachments.photo.max_kilobytes'),
        ]];
    }
}
