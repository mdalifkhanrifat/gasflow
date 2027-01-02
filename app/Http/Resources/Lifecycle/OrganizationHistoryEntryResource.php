<?php

namespace App\Http\Resources\Lifecycle;

use App\Services\Lifecycle\History\OrganizationHistoryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A change as in the history of one record, with the record it is about.
 *
 * @property OrganizationHistoryEntry $resource
 */
class OrganizationHistoryEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $change = $this->resource;

        return [
            ...(new HistoryEntryResource($change->entry))->toArray($request),
            'changes' => $change->changes,
            'entity' => $change->entity,
            'name' => $change->name,
            'building' => $change->building,
        ];
    }
}
