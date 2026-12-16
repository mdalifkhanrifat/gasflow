<?php

namespace App\Actions\Metering;

use App\Models\Metering\MeterType;
use Illuminate\Validation\ValidationException;

/**
 * Adds and edits meter types (platform.catalogue.manage, D80, Phase 7B): a
 * new type with a fixed code; names and descriptions in every language; a
 * type switches on and off, except one the system relies on. The database
 * holds the same rules (permission, fixed code, retained rows, V7.36 and
 * V7.53); the checks here answer with field errors in the user's language.
 */
final class ManageMeterTypes
{
    /**
     * @param  array{code: string, name: array<string, string|null>, description?: array<string, string|null>}  $type
     */
    public function create(array $type): MeterType
    {
        $created = new MeterType;
        $created->forceFill(['code' => $type['code']])
            ->setTranslated('name', $type['name'])
            ->setTranslated('description', $type['description'] ?? [])
            ->save();

        return $created;
    }

    /**
     * @param  array{name: array<string, string|null>, description?: array<string, string|null>}  $texts
     */
    public function describe(MeterType $type, array $texts): MeterType
    {
        $type->setTranslated('name', $texts['name'])
            ->setTranslated('description', $texts['description'] ?? [])
            ->save();

        return $type;
    }

    /**
     * @throws ValidationException
     */
    public function moveTo(MeterType $type, string $status): MeterType
    {
        if ($type->status === $status) {
            return $type;
        }
        if ($type->isRetained()) {
            throw ValidationException::withMessages(['status' => __('metering.meter_type_retained')]);
        }

        return $type->transitionTo($status);
    }
}
