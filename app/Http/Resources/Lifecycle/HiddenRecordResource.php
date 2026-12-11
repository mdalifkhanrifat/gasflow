<?php

namespace App\Http\Resources\Lifecycle;

use App\Services\Lifecycle\RecycleBin\HiddenRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One hidden row: its key and title, the record (secrets redacted), who hid
 * it, when and why. Device and place only with audit.view (D78-3).
 *
 * @property HiddenRecord $resource
 */
class HiddenRecordResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $hidden = $this->resource;

        $row = [
            'entity' => $hidden->entity,
            'record_key' => $hidden->recordKey,
            'title' => $hidden->title,
            'record' => $hidden->record,
            'deleted_at' => $hidden->deletedAt->toIso8601String(),
            'deleted_by' => $hidden->deletedByName,
            'reason' => $hidden->reason,
        ];

        if (! ($request->user()?->can('audit.view') ?? false)) {
            return $row;
        }

        return $row + [
            'client_type' => $hidden->clientType,
            'device_kind' => $hidden->deviceKind,
            'ip_city' => $hidden->ipCity,
            'ip_country' => $hidden->ipCountry,
            'geo' => $hidden->geoLat === null || $hidden->geoLon === null ? null : ['lat' => $hidden->geoLat, 'lon' => $hidden->geoLon],
        ];
    }
}
