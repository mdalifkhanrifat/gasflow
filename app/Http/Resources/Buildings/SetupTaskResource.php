<?php

namespace App\Http\Resources\Buildings;

use App\Models\Buildings\SetupTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A setup task as the API shows it, inside its building: its area (with its
 * name in every language), zone, assignee and who completed it (people by
 * public id).
 *
 * @mixin SetupTask
 */
class SetupTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'area' => ['code' => $this->setup_area_code, 'name' => $this->area?->translated('name')],
            'zone' => $this->zone === null ? null : ['id' => $this->zone->id, 'code' => $this->zone->code, 'name' => $this->zone->name],
            'assignee' => $this->assignee === null ? null : ['id' => $this->assignee->public_id, 'name' => $this->assignee->name],
            'due_date' => $this->due_date?->toDateString(),
            'notes' => $this->notes,
            'status' => $this->status,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'completed_by' => $this->completer === null ? null : ['id' => $this->completer->public_id, 'name' => $this->completer->name],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
