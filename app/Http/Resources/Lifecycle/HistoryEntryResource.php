<?php

namespace App\Http\Resources\Lifecycle;

use App\Services\Lifecycle\History\HistoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One change of a record: what (old → new), who, when and why. by_system
 * tells a change without a user from one by a user whose name the reader may
 * not see (changed_by null). Device and place only with audit.view (D78-3).
 *
 * @property HistoryEntry $resource
 */
class HistoryEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;

        $row = [
            'id' => $entry->id,
            'at' => $entry->changedAt->toIso8601String(),
            'operation' => $entry->operation,
            'changes' => $entry->changes,
            'changed_by' => $entry->actorName,
            'by_system' => $entry->actorId === null,
            'reason' => $entry->reason,
        ];

        if (! ($request->user()?->can('audit.view') ?? false)) {
            return $row;
        }

        return $row + [
            'client_type' => $entry->clientType,
            'device_kind' => $entry->deviceKind,
            'ip_city' => $entry->ipCity,
            'ip_country' => $entry->ipCountry,
            'geo' => $entry->geoLat === null || $entry->geoLon === null ? null : ['lat' => $entry->geoLat, 'lon' => $entry->geoLon],
        ];
    }
}
