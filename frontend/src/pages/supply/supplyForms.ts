import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { dayIn, plainNumber } from '../meters/meters';
import type { SupplyReceipt } from './supply';

type Locale = ReturnType<typeof useLocale>;

// A new receipt, or the changed details of a draft; url is that of the
// building's receipts. The server works out the total.
export function receiptForm(
    { t }: Locale,
    url: string,
    timezone: string,
    receipt?: SupplyReceipt,
): RecordCreateDefinition {
    return {
        label: t(receipt ? 'supply.work.edit' : 'supply.add'),
        description: t('supply.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'supply_no',
                label: t('supply.number'),
                defaultValue: receipt?.supply_no,
            },
            {
                name: 'supply_date',
                label: t('supply.date'),
                type: 'date',
                defaultValue: receipt?.supply_date ?? dayIn(timezone),
            },
            {
                name: 'supplier_name',
                label: t('supply.supplier'),
                defaultValue: receipt?.supplier_name,
            },
            {
                name: 'supplier_reference',
                label: t('supply.reference'),
                hint: t('supply.reference_hint'),
                defaultValue: receipt?.supplier_reference ?? '',
                optional: true,
            },
            {
                name: 'quantity',
                label: t('supply.quantity'),
                type: 'number',
                min: 0.001,
                step: 0.001,
                defaultValue: plainNumber(receipt?.quantity ?? null),
            },
            {
                name: 'unit_cost',
                label: t('supply.unit_cost'),
                hint: t('supply.unit_cost_hint'),
                type: 'number',
                min: 0,
                step: 0.0001,
                defaultValue: plainNumber(receipt?.unit_cost ?? null),
            },
            {
                name: 'notes',
                label: t('meters.note'),
                hint: t('supply.note_hint'),
                defaultValue: receipt?.notes ?? '',
                optional: true,
            },
        ],
        save: async (values) => {
            await (receipt
                ? writeJson(`${url}/${receipt.id}`, values)
                : writeJson(url, values, 'POST'));
        },
    };
}

export function cancelForm(
    { t }: Locale,
    url: string,
    receipt: SupplyReceipt,
): RecordCreateDefinition {
    return {
        label: t('supply.work.cancel'),
        description: `${receipt.supply_no} - ${receipt.supplier_name}`,
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(`${url}/${receipt.id}/status`, {
                ...values,
                status: 'cancelled',
            });
        },
    };
}
