<?php

namespace App\Actions\Organizations;

use App\Models\Organizations\Organization;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;

/**
 * Edits the profile of the request's organization (organization.update).
 * Another organization gets the answer of an unknown one.
 */
final class UpdateOrganization
{
    /**
     * @param  array<string, mixed>  $profile
     *
     * @throws ModelNotFoundException
     */
    public function handle(string $publicId, array $profile): Organization
    {
        $organization = Organization::query()->where('public_id', $publicId)->first();

        if ($organization === null || Gate::denies('update', $organization)) {
            throw (new ModelNotFoundException)->setModel(Organization::class);
        }

        $organization->forceFill($profile)->save();

        return $organization;
    }
}
