<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\PipelineZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and deletes the pipeline zones of a building (setup.manage,
 * module.system_setup). The database holds the same rules (permission,
 * feature, owner or building_manager grant, unique code, an open task keeps
 * the zone; V7.50); the checks here answer with field errors in the user's
 * language.
 */
final class ManagePipelineZones
{
    /** Setup task statuses that keep their zone (V7.50). */
    public const array OPEN_TASK_STATUSES = ['pending', 'in_progress', 'blocked'];

    /**
     * @param  array<string, mixed>  $details  validated by SavePipelineZoneRequest
     */
    public function create(Building $building, array $details): PipelineZone
    {
        $zone = new PipelineZone;
        $zone->forceFill([...$details, 'building_id' => $building->id])->save();

        return $zone->refresh();
    }

    /**
     * @param  array<string, mixed>  $details  validated by SavePipelineZoneRequest
     */
    public function update(PipelineZone $zone, array $details): PipelineZone
    {
        $zone->forceFill($details)->save();

        return $zone->refresh();
    }

    /**
     * @throws ValidationException while a setup task in the zone is open
     */
    public function delete(PipelineZone $zone): void
    {
        if (DB::table('building_setup_tasks')->where('pipeline_zone_id', $zone->id)->where('is_deleted', false)
            ->whereIn('status', self::OPEN_TASK_STATUSES)->exists()) {
            throw ValidationException::withMessages(['zone' => __('buildings.zone_has_open_tasks')]);
        }

        $zone->delete();
    }
}
