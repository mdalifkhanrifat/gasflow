<?php

namespace App\Http\Resources\Metering;

use App\Models\Metering\MeterReading;
use App\Models\Metering\MeterReadingRevision;
use App\Models\Metering\ReadingApproval;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A reading with its decisions and, once superseded, what took its place
 * (after loadDetail()). It names no occupant, as a caretaker reads it too.
 *
 * @mixin MeterReading
 */
class MeterReadingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $flat = $this->placement?->flat;
        $why = $this->replaces?->revisions->last();

        return [
            'id' => $this->id,
            'period_id' => $this->reading_period_id,
            'meter' => ['id' => $this->meter_id, 'meter_number' => $this->meter?->meter_number, 'meter_type' => $this->meter?->meter_type, 'status' => $this->meter?->status],
            'flat' => $flat === null ? null : ['id' => $flat->id, 'code' => $flat->code],
            'status' => $this->status,
            'previous_reading' => $this->previous_reading,
            'current_reading' => $this->current_reading,
            'meter_factor' => $this->meter_factor_snapshot,
            'consumption' => $this->consumption,
            'rolled_over' => (float) $this->current_reading < (float) $this->previous_reading,
            'taken_at' => $this->reading_taken_at->toIso8601String(),
            'note' => $this->notes,
            'photo' => $this->photo === null ? null : [
                'mime_type' => $this->photo->mime_type,
                'size_bytes' => $this->photo->size_bytes,
                'uploaded_at' => $this->photo->created_at->toIso8601String(),
            ],
            'submitted_by' => $this->person($this->submitter),
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'decisions' => $this->approvals->map(fn (ReadingApproval $approval): array => [
                'decision' => $approval->decision,
                'reason' => $approval->reason,
                'decided_by' => $this->person($approval->reviewer),
                'decided_at' => $approval->reviewed_at->toIso8601String(),
            ])->all(),
            'replaces' => $this->replaces === null ? null : [
                'id' => $this->replaces->id,
                'current_reading' => $this->replaces->current_reading,
                'consumption' => $this->replaces->consumption,
                'reason' => $why?->reason,
                'corrected_by' => $this->person($why?->submitter),
                'corrected_at' => $why?->created_at->toIso8601String(),
            ],
            'corrections' => $this->revisions->map(fn (MeterReadingRevision $revision): array => [
                'reason' => $revision->reason,
                'current_reading' => $revision->current_reading,
                'consumption' => $revision->consumption,
                'corrected_by' => $this->person($revision->submitter),
                'corrected_at' => $revision->created_at->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array{id: string, name: string}|null null for someone the reader does not see
     */
    private function person(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->public_id, 'name' => $user->name];
    }
}
