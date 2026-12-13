<?php

namespace App\Services\Lifecycle\History;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * The history of one record of any lifecycle table (design 08 §2.4, §9), from
 * both trails: data_change_logs, and the status_change_logs entries it does
 * not hold (tables with log_data_changes = false). The trails never hold a
 * secret: the database redacts it when it writes them.
 *
 * The caller checks that the user may read the record. Row-level security of
 * the trails still applies: the context organization's entries; an entry
 * written without an organization only to its actor and the super admin (D60).
 * What the platform changed in an organization's own record comes to that
 * organization from platform_written_changes(): what, when and why, without
 * the person, device or place (D79).
 */
final class RecordHistory
{
    private const array DEVICE_AND_PLACE = ['client_type', 'device_kind', 'ip_city', 'ip_country', 'geo_lat', 'geo_lon'];

    /** A null for each of them, from a source without them. */
    private const string NO_DEVICE_OR_PLACE = 'null, null, null, null, null, null';

    public function __construct(private readonly ConnectionInterface $connection) {}

    /**
     * The record's changes, oldest first.
     *
     * @return LengthAwarePaginator<int, HistoryEntry>
     */
    public function of(string $entity, string $recordKey, int $perPage = 25, int $page = 1): LengthAwarePaginator
    {
        $trails = $this->dataChanges($entity, $recordKey)
            ->unionAll($this->statusOnlyChanges($entity, $recordKey))
            ->unionAll($this->platformChanges($entity, $recordKey));

        return $this->connection->table($trails, 'h')
            ->leftJoin('users as u', 'u.id', '=', 'h.actor_user_id')
            ->select(['h.*', 'u.name as actor_name'])
            // Changes of one transaction share changed_at; the id keeps their order
            // (the status trail has ids of its own).
            ->orderBy('h.changed_at')
            ->orderByRaw("h.source = 'status'")
            ->orderBy('h.id')
            ->paginate($perPage, page: $page)
            ->through(fn (mixed $row): HistoryEntry => self::toEntry((array) $row));
    }

    private function dataChanges(string $entity, string $recordKey): Builder
    {
        return $this->connection->table('data_change_logs')
            ->selectRaw("'data' as source, case when actor_user_id is null then 'system' else 'user' end as actor")
            ->addSelect(['id', 'changed_at', 'operation', 'old_values', 'new_values', 'actor_user_id', 'reason', ...self::DEVICE_AND_PLACE])
            ->where('entity_name', $entity)
            ->where('record_key', $recordKey);
    }

    /**
     * Both trails are written in the same transaction, so they share changed_at.
     */
    private function statusOnlyChanges(string $entity, string $recordKey): Builder
    {
        return $this->connection->table('status_change_logs as s')
            ->selectRaw("'status' as source, case when s.actor_user_id is null then 'system' else 'user' end as actor, s.id, s.changed_at,
                case when s.to_is_deleted and not s.from_is_deleted then 'hide'
                     when s.from_is_deleted and not s.to_is_deleted then 'restore'
                     else 'update' end as operation,
                jsonb_build_object('status', s.from_status, 'is_active', s.from_is_active, 'is_deleted', s.from_is_deleted) as old_values,
                jsonb_build_object('status', s.to_status, 'is_active', s.to_is_active, 'is_deleted', s.to_is_deleted) as new_values,
                s.actor_user_id, s.reason")
            ->selectRaw(self::NO_DEVICE_OR_PLACE)
            ->where('s.entity_name', $entity)
            ->where('s.record_key', $recordKey)
            ->whereNotExists(fn (Builder $data) => $data->from('data_change_logs as d')
                ->whereColumn('d.entity_name', 's.entity_name')
                ->whereColumn('d.record_key', 's.record_key')
                ->whereColumn('d.changed_at', 's.changed_at'));
    }

    private function platformChanges(string $entity, string $recordKey): Builder
    {
        return $this->connection->table('data_change_logs')
            ->fromRaw('platform_written_changes(?, ?) as p', [$entity, $recordKey])
            ->selectRaw("'platform' as source, case when p.by_system then 'system' else 'platform' end as actor,
                p.id, p.changed_at, p.operation, p.old_values, p.new_values, null::bigint as actor_user_id, p.reason")
            ->selectRaw(self::NO_DEVICE_OR_PLACE);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function toEntry(array $row): HistoryEntry
    {
        $geoLat = self::text($row, 'geo_lat');
        $geoLon = self::text($row, 'geo_lon');

        return new HistoryEntry(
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
