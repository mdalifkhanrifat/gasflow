<?php

namespace App\Actions\Attachments;

use App\Models\Attachments\Attachment;
use App\Models\Buildings\Building;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Keeps a private file of a building together with what it proves. The file
 * is written before the transaction, so no lock waits for the disk, and
 * removed again when the transaction fails.
 */
final class StoreAttachment
{
    /**
     * @template TResult
     *
     * @param  callable(Attachment): TResult  $attach  links the file, in the same transaction
     * @return TResult
     */
    public function store(Building $building, string $contents, string $mimeType, string $extension, callable $attach): mixed
    {
        $diskName = config()->string('attachments.disk');
        $disk = Storage::disk($diskName);
        $key = sprintf('buildings/%d/%s.%s', $building->id, Str::lower((string) Str::ulid()), $extension);

        try {
            $disk->put($key, $contents);

            return DB::transaction(function () use ($building, $diskName, $key, $contents, $mimeType, $attach): mixed {
                $attachment = (new Attachment)->forceFill([
                    'building_id' => $building->id, 'storage_disk' => $diskName, 'object_key' => $key,
                    'mime_type' => $mimeType, 'size_bytes' => strlen($contents), 'sha256' => hash('sha256', $contents),
                ]);
                $attachment->save();

                return $attach($attachment);
            });
        } catch (Throwable $exception) {
            // What went wrong first is what the caller must hear about.
            rescue(fn () => $disk->delete($key));

            throw $exception;
        }
    }
}
