<?php

namespace App\Services\Lifecycle\History;

use Carbon\CarbonImmutable;

/**
 * One change of a record: what changed (old → new, secrets redacted), who did
 * it, when, why, and from which device and place.
 */
final readonly class HistoryEntry
{
    /**
     * @param  string  $operation  insert / update / hide / restore
     * @param  list<array{column: string, old: mixed, new: mixed}>  $changes  empty for an insert
     * @param  string  $actor  user / platform (its staff, unnamed, D79) / system
     * @param  string|null  $actorName  a user the reader may see, else null
     */
    public function __construct(
        public string $id,
        public CarbonImmutable $changedAt,
        public string $operation,
        public array $changes,
        public string $actor,
        public ?string $actorName,
        public ?string $reason,
        public ?string $clientType,
        public ?string $deviceKind,
        public ?string $ipCity,
        public ?string $ipCountry,
        public ?float $geoLat,
        public ?float $geoLon,
    ) {}
}
