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

    /**
     * From a row of a trail, or of both (`source` tells which).
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromRow(array $row): self
    {
        $geoLat = self::text($row, 'geo_lat');
        $geoLon = self::text($row, 'geo_lon');

        return new self(
            id: self::text($row, 'source').'-'.self::text($row, 'id'),
            changedAt: CarbonImmutable::parse((string) self::text($row, 'changed_at')),
            operation: (string) self::text($row, 'operation'),
            changes: self::changes($row),
            actor: (string) self::text($row, 'actor'),
            actorName: self::text($row, 'actor_name'),
            reason: self::text($row, 'reason'),
            clientType: self::text($row, 'client_type'),
            deviceKind: self::text($row, 'device_kind'),
            ipCity: self::text($row, 'ip_city'),
            ipCountry: self::text($row, 'ip_country'),
            geoLat: $geoLat === null ? null : (float) $geoLat,
            geoLon: $geoLon === null ? null : (float) $geoLon,
        );
    }

    /**
     * Old → new per changed column. An insert has no old values: it only says
     * the record was created.
     *
     * @param  array<string, mixed>  $row
     * @return list<array{column: string, old: mixed, new: mixed}>
     */
    private static function changes(array $row): array
    {
        /** @var array<string, mixed> $old */
        $old = json_decode(self::text($row, 'old_values') ?? '[]', true);
        /** @var array<string, mixed> $new */
        $new = json_decode(self::text($row, 'new_values') ?? '[]', true);

        $changes = [];
        foreach ($old as $column => $value) {
            // The data trail holds only changed columns (a secret reads "[redacted]"
            // on both sides); the status trail always holds its three.
            if ($row['source'] !== 'status' || $value !== ($new[$column] ?? null)) {
                $changes[] = ['column' => $column, 'old' => $value, 'new' => $new[$column] ?? null];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function text(array $row, string $column): ?string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }
}
