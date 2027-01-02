<?php

namespace App\Services\Lifecycle\History;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\Cursor;
use Illuminate\Pagination\CursorPaginator;

/**
 * What the people of an organization wrote, in all the records somebody would
 * ask about, the latest first (Phase 11D). Read from data_change_logs; what
 * the system keeps for itself (ledger lines, devices, links) is left out. The
 * caller checks audit.view, which row-level security asks too.
 *
 * @phpstan-type Filters array{area?: string|null, person?: string|null, from?: string|null, to?: string|null}
 */
final readonly class OrganizationHistory
{
    /** The tables of each part of the page. A new one also needs a line in RecordNames::QUERIES. */
    public const array AREAS = [
        'buildings' => ['buildings', 'flats', 'pipeline_zones', 'building_ownerships'],
        'customers' => ['customers', 'flat_occupancies'],
        'meters' => ['meters', 'meter_assignments', 'meter_occupancy_assignments', 'reading_periods', 'meter_readings', 'meter_reconciliations'],
        'gas' => ['tariff_versions', 'building_charge_rules', 'building_billing_settings', 'building_vendor_assignments', 'gas_supply_receipts', 'supply_changes', 'tariff_retro_adjustments'],
        'bills' => ['billing_cycles', 'invoices', 'credit_notes', 'billing_disputes', 'installation_agreements'],
        'payments' => ['payments', 'refunds', 'ledger_closings'],
        'people' => ['organization_memberships', 'membership_roles', 'building_memberships', 'building_membership_roles', 'building_access_grants'],
        'settings' => ['organizations', 'notification_templates', 'organization_sms_gateways', 'organization_payment_gateways'],
    ];

    /** What a new record tells besides its name. */
    private const array TOLD_WHEN_NEW = [
        'flat_occupancies' => ['valid_from'],
        'meter_readings' => ['previous_reading', 'current_reading'],
        'tariff_versions' => ['rate', 'effective_from'],
        'building_charge_rules' => ['amount', 'effective_from'],
        'gas_supply_receipts' => ['upstream_supplier_name', 'quantity', 'total_cost'],
        'supply_changes' => ['supplier_name'],
        'invoices' => ['total'],
        'credit_notes' => ['amount', 'reason'],
        'installation_agreements' => ['principal_amount', 'installment_count'],
        'payments' => ['amount', 'reference'],
        'refunds' => ['amount', 'reason'],
    ];

    /** Columns that only repeat the change, or that nobody reads: who and when stand beside it. */
    private const string TECHNICAL = '/(_by|_id|_snapshot)$|^(is_deleted|deleted_at|approved_at|generated_at|locked_at|resolved_at|issued_at|submitted_at|reviewed_at|verified_at|processed_at|joined_at|cancelled_at|written_off_at)$/';

    public function __construct(private ConnectionInterface $connection, private RecordNames $names) {}

    /**
     * A page of changes, and the cursor of the next one: null after the last.
     *
     * @param  Filters  $filters
     * @return array{entries: list<OrganizationHistoryEntry>, next_cursor: string|null}
     */
    public function of(int $organizationId, array $filters, string $timezone, ?string $cursor = null, int $perPage = 50): array
    {
        $area = $filters['area'] ?? null;
        $person = $filters['person'] ?? null;
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;
        /** @var CursorPaginator<int, mixed> $page */
        $page = $this->connection->table('data_change_logs as h')
            ->leftJoin('users as u', 'u.id', '=', 'h.actor_user_id')
            ->select(['h.id', 'h.changed_at', 'h.entity_name', 'h.record_key', 'h.operation', 'h.old_values', 'h.new_values', 'h.actor_user_id',
                'h.reason', 'h.client_type', 'h.device_kind', 'h.ip_city', 'h.ip_country', 'h.geo_lat', 'h.geo_lon', 'u.name as actor_name'])
            ->selectRaw("'data' as source, case when h.actor_user_id is null then 'system' else 'user' end as actor")
            ->where('h.organization_id', $organizationId)
            ->whereIn('h.entity_name', $area === null ? array_merge(...array_values(self::AREAS)) : self::AREAS[$area])
            ->when($person !== null, fn (Builder $query) => $query->where('u.public_id', $person))
            ->when($from !== null, fn (Builder $query) => $query->where('h.changed_at', '>=', CarbonImmutable::parse((string) $from, $timezone)->utc()))
            ->when($to !== null, fn (Builder $query) => $query->where('h.changed_at', '<', CarbonImmutable::parse((string) $to, $timezone)->addDay()->utc()))
            ->orderByDesc('h.changed_at')
            ->orderByDesc('h.id')
            ->cursorPaginate($perPage, cursor: Cursor::fromEncoded($cursor));

        $keys = [];
        /** @var object{entity_name: string, record_key: string} $row */
        foreach ($page->items() as $row) {
            $keys[$row->entity_name][] = $row->record_key;
        }
        $names = $this->names->of($keys);

        $entries = [];
        foreach ($page->items() as $item) {
            /** @var array{entity_name: string, record_key: string, operation: string, new_values: string|null} $row */
            $row = (array) $item;
            $entity = $row['entity_name'];
            $entry = HistoryEntry::fromRow($row);
            $name = $names[$entity][$row['record_key']] ?? ['name' => null, 'building' => null];
            $changes = $row['operation'] === 'insert'
                ? self::told($entity, $row['new_values'])
                : array_values(array_filter($entry->changes, fn (array $change): bool => preg_match(self::TECHNICAL, $change['column']) !== 1));
            if ($row['operation'] === 'update' && $changes === []) {
                continue; // nothing to tell: only a link or a stamp was set
            }
            $entries[] = new OrganizationHistoryEntry($entry, $entity, $name['name'], $name['building'], $changes);
        }

        return ['entries' => $entries, 'next_cursor' => $page->nextCursor()?->encode()];
    }

    /**
     * The members of the organization, to choose whose changes to see.
     *
     * @return list<array{id: string, name: string}>
     */
    public function people(int $organizationId): array
    {
        return array_values($this->connection->table('organization_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.organization_id', $organizationId)
            ->where('m.is_deleted', false)
            ->orderBy('u.name')
            ->get(['u.public_id as id', 'u.name'])
            ->map(function (mixed $row): array {
                /** @var array{id: string, name: string} $row */
                $row = (array) $row;

                return $row;
            })->all());
    }

    /**
     * @return list<array{column: string, old: mixed, new: mixed}>
     */
    private static function told(string $entity, ?string $newValues): array
    {
        /** @var array<string, mixed> $new */
        $new = json_decode($newValues ?? '[]', true);
        $told = [];
        foreach (self::TOLD_WHEN_NEW[$entity] ?? [] as $column) {
            if (($new[$column] ?? null) !== null) {
                $told[] = ['column' => $column, 'old' => null, 'new' => $new[$column]];
            }
        }

        return $told;
    }
}
