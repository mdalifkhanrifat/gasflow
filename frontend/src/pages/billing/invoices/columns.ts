import type { TableColumn } from '@/components/app/tables/columns';
import type { useLocale } from '@/composables/useLocale';
import { type Invoice } from '../billing';

// The columns of a list of bills, sorted by the server.
export function invoiceColumns(
    t: ReturnType<typeof useLocale>['t'],
): TableColumn<Invoice>[] {
    return [
        {
            key: 'invoice_no',
            label: t('dashboard.invoice'),
            value: (row) => row.invoice_no,
            sortable: true,
        },
        {
            key: 'flat',
            label: t('module.flat'),
            value: (row) => row.flat ?? '',
            sortable: true,
        },
        {
            key: 'customer',
            label: t('module.customer'),
            value: (row) => row.customer,
            sortable: true,
        },
        {
            key: 'consumption',
            label: t('readings.usage'),
            value: (row) =>
                row.consumption === null ? '' : Number(row.consumption),
            type: 'number',
            sortable: true,
        },
        {
            key: 'total',
            label: t('dashboard.amount'),
            value: (row) => Number(row.total),
            type: 'money',
            sortable: true,
        },
        {
            key: 'status',
            label: t('module.status'),
            value: (row) => row.status,
            type: 'status',
            statusEntity: 'invoices',
            sortable: true,
        },
    ];
}
