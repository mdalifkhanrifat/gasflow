import { useLocale } from '@/composables/useLocale';
import type { HistoryEntry } from '@/composables/useRecordHistory';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatDate, formatDateTime, formatNumber } from '@/lib/format';

type Change = HistoryEntry['changes'][number];

// A change of a record in the words of the reader: for the history of one
// record and for that of the organization.
export function useHistoryText() {
    const { t, locale } = useLocale();
    const { statusLabel } = useStatusCatalogue();
    const word = (key: string): string => t(key as Parameters<typeof t>[0]);

    // What the title already says (hidden, restored, the status and is_active
    // that follows it) is not listed again.
    function listedChanges(entry: HistoryEntry): Change[] {
        const moved = entry.changes.some(
            (change) => change.column === 'status',
        );
        return entry.changes.filter(
            ({ column }) =>
                !['is_deleted', 'deleted_at', 'status'].includes(column) &&
                !(moved && column === 'is_active'),
        );
    }

    // A message to customers, "invoice.issued:sms", or any other value.
    function shownItem(value: unknown): string {
        const [event, channel] = String(value).split(':');
        const name = word(`message.event.${event!.replace('.', '_')}`);
        return name && channel
            ? `${name} (${word(`message.channel.${channel}`) || channel})`
            : shown(value);
    }

    function shown(value: unknown): string {
        if (value === null || value === undefined || value === '') {
            return '—';
        }
        if (typeof value === 'boolean') {
            return t(value ? 'history.yes' : 'history.no');
        }
        if (typeof value === 'number') {
            return formatNumber(value, locale.value);
        }
        if (Array.isArray(value)) {
            return value.map(shownItem).join(', ') || '—';
        }
        if (typeof value !== 'string') {
            return JSON.stringify(value);
        }
        if (value === '[redacted]') {
            return t('history.secret');
        }
        if (/^\d{4}-\d{2}-\d{2}T/.test(value)) {
            return formatDateTime(value, locale.value);
        }
        return /^\d{4}-\d{2}-\d{2}$/.test(value)
            ? formatDate(value, locale.value, true)
            : value;
    }

    // "Rate: 60 → 65"; for a new record "Rate: 60".
    function changeText(change: Change, operation?: string): string {
        const name =
            word(`history.column.${change.column}`) ||
            change.column.replaceAll('_', ' ');
        return operation === 'insert'
            ? `${name}: ${shown(change.new)}`
            : `${name}: ${shown(change.old)} → ${shown(change.new)}`;
    }

    function title(entry: HistoryEntry, entity: string): string {
        const move = entry.changes.find((change) => change.column === 'status');
        if (entry.operation !== 'update' || !move) {
            return t(`history.${entry.operation}`);
        }
        const status = (code: unknown) => statusLabel(entity, String(code));
        return `${status(move.old)} → ${status(move.new)}`;
    }

    function actor(entry: HistoryEntry): string {
        if (entry.actor === 'user') {
            return entry.changed_by ?? t('history.another_user');
        }
        return entry.actor === 'platform' ? 'GasFlow' : t('history.system');
    }

    // Who, on what and where.
    function detail(entry: HistoryEntry): string {
        const kind = entry.device_kind;
        return [
            actor(entry),
            kind && kind !== 'unknown'
                ? word(`history.device.${kind}`) || kind
                : '',
            [entry.ip_city, entry.ip_country].filter(Boolean).join(', '),
        ]
            .filter(Boolean)
            .join(' · ');
    }

    return { listedChanges, shown, changeText, title, detail };
}
