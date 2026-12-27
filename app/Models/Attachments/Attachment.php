<?php

namespace App\Models\Attachments;

use App\Models\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A private file that proves something, such as the photo of a reading
 * (V7.57). Written once by StoreAttachment and never changed; reached only
 * through what it proves, whose policy decides who sees it.
 *
 * @property int $id
 * @property int|null $building_id
 * @property int|null $uploaded_by the current user, filled in by the database
 * @property string $storage_disk
 * @property string $object_key
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $sha256
 * @property Carbon $created_at
 */
class Attachment extends Model
{
    use HasLifecycle;
}
