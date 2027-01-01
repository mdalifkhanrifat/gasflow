<?php

namespace App\Services\Billing;

use App\Models\Buildings\Building;
use App\Services\Lifecycle\StatusRegistry;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Whether a billing record may take a step: the step exists, the user holds
 * its permission in the building and the reason it needs is given, as
 * status_transitions says.
 */
final class BillingSteps
{
    public function __construct(private readonly StatusRegistry $statuses) {}

    /**
     * @throws ValidationException when it may not move there, or the reason is missing
     */
    public function allow(Building $building, string $entity, string $from, string $to, ?string $reason): void
    {
        if (! $this->statuses->canTransition($entity, $from, $to)) {
            $this->refuse('status', 'move_refused');
        }
        $permission = $this->statuses->permissionFor($entity, $from, $to);
        if ($permission !== null) {
            Gate::authorize($permission, $building);
        }
        if ($reason === null && $this->statuses->requiresReason($entity, $from, $to)) {
            $this->refuse('reason', 'reason_needed');
        }
    }

    /**
     * @param  array<string, string>  $values  for the message's placeholders
     *
     * @throws ValidationException
     */
    public function refuse(string $field, string $message, array $values = []): never
    {
        throw ValidationException::withMessages([$field => __("billing.{$message}", $values)]);
    }
}
