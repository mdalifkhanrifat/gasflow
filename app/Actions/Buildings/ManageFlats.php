<?php

namespace App\Actions\Buildings;

use App\Models\Buildings\Building;
use App\Models\Buildings\Flat;
use App\Services\Licensing\LicenseLimits;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds, changes and deletes the flats of a building (flat.manage; D81). The
 * database holds the same rules (permission, owner or building_manager grant,
 * unique code, a current occupancy keeps the flat); the checks here answer
 * with field errors in the user's language.
 */
final class ManageFlats
{
    public function __construct(private readonly LicenseLimits $limits) {}

    /**
     * @param  array<string, mixed>  $details  validated by SaveFlatRequest
     */
    public function create(Building $building, array $details): Flat
    {
        $this->limits->ensureRoomFor('flats');
        $flat = new Flat;
        $flat->forceFill([...$details, 'building_id' => $building->id])->save();

        return $flat;
    }

    /**
     * @param  array<string, mixed>  $details  validated by SaveFlatRequest
     */
    public function update(Flat $flat, array $details): Flat
    {
        $flat->forceFill($details)->save();

        return $flat->refresh();
    }

    public function moveTo(Flat $flat, string $status): Flat
    {
        return $flat->transitionTo($status);
    }

    /**
     * @throws ValidationException while someone lives there or is about to (a cancelled occupancy does not count)
     */
    public function delete(Flat $flat): void
    {
        if (DB::table('flat_occupancies')->where('flat_id', $flat->id)->where('is_deleted', false)
            ->whereIn('status', ['active', 'ended'])
            ->whereRaw('(valid_to is null or valid_to >= current_date)')->exists()) {
            throw ValidationException::withMessages(['flat' => __('buildings.flat_is_occupied')]);
        }

        $flat->delete();
    }
}
