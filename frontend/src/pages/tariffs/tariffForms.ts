import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { plainNumber } from '../meters/meters';
import {
    calculations,
    type Charge,
    frequencies,
    isRunning,
    type PriceRow,
    type Rate,
} from './tariffs';

type T = ReturnType<typeof useLocale>['t'];

const saveTo =
    (url: string, id?: number): RecordCreateDefinition['save'] =>
    async (values) => {
        await (id === undefined
            ? writeJson(url, values, 'POST')
            : writeJson(`${url}/${id}`, values));
    };

// A new rate, or the changed details of a draft. Gas is measured in m³ only.
export function rateForm(
    t: T,
    url: string,
    today: string,
    rate?: Rate,
): RecordCreateDefinition {
    const save = saveTo(url, rate?.id);
    return {
        label: t(rate ? 'tariffs.work.edit' : 'tariffs.rates.add'),
        description: t('tariffs.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'name',
                label: t('tariffs.name'),
                hint: t('tariffs.rates.name_hint'),
                defaultValue: rate?.name,
            },
            {
                name: 'rate',
                label: t('tariffs.rates.price'),
                type: 'number',
                min: 0.0001,
                step: 0.0001,
                defaultValue: plainNumber(rate?.rate ?? null),
            },
            {
                name: 'effective_from',
                label: t('tariffs.from'),
                hint: t('tariffs.rates.from_hint'),
                type: 'date',
                defaultValue: rate?.effective_from ?? today,
            },
            {
                name: 'approval_reference',
                label: t('tariffs.rates.reference'),
                hint: t('tariffs.rates.reference_hint'),
                defaultValue: rate?.approval_reference ?? '',
                optional: true,
            },
        ],
        save: (values) => save({ ...values, unit: rate?.unit ?? 'm3' }),
    };
}

export function chargeForm(
    t: T,
    url: string,
    today: string,
    charge?: Charge,
): RecordCreateDefinition {
    return {
        label: t(charge ? 'tariffs.work.edit' : 'tariffs.charges.add'),
        description: t('tariffs.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'name',
                label: t('tariffs.name'),
                hint: t('tariffs.charges.name_hint'),
                defaultValue: charge?.name,
            },
            {
                name: 'charge_code',
                label: t('tariffs.charges.code'),
                hint: t('tariffs.charges.code_hint'),
                defaultValue: charge?.charge_code,
            },
            {
                name: 'calculation_type',
                label: t('tariffs.charges.calculation'),
                defaultValue: charge?.calculation_type ?? calculations[0],
                options: calculations.map((value) => ({
                    value,
                    label: t(`tariffs.calculation.${value}`),
                })),
            },
            {
                name: 'amount',
                label: t('tariffs.charges.amount'),
                hint: t('tariffs.charges.amount_hint'),
                type: 'number',
                min: 0.0001,
                step: 0.0001,
                defaultValue: plainNumber(charge?.amount ?? null),
            },
            {
                name: 'effective_from',
                label: t('tariffs.from'),
                type: 'date',
                defaultValue: charge?.effective_from ?? today,
            },
            {
                name: 'effective_to',
                label: t('tariffs.to'),
                hint: t('tariffs.charges.to_hint'),
                type: 'date',
                defaultValue: charge?.effective_to ?? '',
                optional: true,
            },
        ],
        save: saveTo(url, charge?.id),
    };
}

// A price is never deleted: it is withdrawn, with the reason.
export function withdrawForm(
    t: T,
    url: string,
    row: PriceRow,
): RecordCreateDefinition {
    return {
        label: t(
            isRunning(row) ? 'tariffs.work.withdraw' : 'tariffs.work.discard',
        ),
        description: isRunning(row)
            ? `${row.name}. ${t('tariffs.withdraw_hint')}`
            : row.name,
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(`${url}/${row.id}/status`, {
                ...values,
                status: 'retired',
            });
        },
    };
}

export function lastDayForm(
    t: T,
    url: string,
    row: PriceRow,
): RecordCreateDefinition {
    return {
        label: t('tariffs.work.last_day'),
        description: row.name,
        fields: [
            {
                name: 'effective_to',
                label: t('tariffs.to'),
                hint: t('tariffs.charges.to_hint'),
                type: 'date',
                min: row.effective_from,
                defaultValue: row.effective_to ?? '',
                optional: true,
            },
        ],
        save: async (values) => {
            await writeJson(`${url}/${row.id}/last-day`, {
                effective_to: values.effective_to ?? null,
            });
        },
    };
}

export function scheduleForm(
    t: T,
    url: string,
    today: string,
): RecordCreateDefinition {
    return {
        label: t('tariffs.schedule.add'),
        description: t('tariffs.schedule.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'effective_from',
                label: t('tariffs.from'),
                type: 'date',
                defaultValue: `${today.slice(0, 8)}01`,
            },
            {
                name: 'frequency',
                label: t('tariffs.schedule.frequency'),
                defaultValue: frequencies[0],
                options: frequencies.map((value) => ({
                    value,
                    label: t(`tariffs.frequency.${value}`),
                })),
            },
            {
                name: 'cycle_start_day',
                label: t('tariffs.schedule.first_day'),
                hint: t('tariffs.schedule.first_day_hint'),
                type: 'number',
                min: 1,
                step: 1,
                defaultValue: '1',
            },
            {
                name: 'second_start_day',
                label: t('tariffs.schedule.second_day'),
                hint: t('tariffs.schedule.second_day_hint'),
                type: 'number',
                min: 2,
                step: 1,
                optional: true,
            },
            {
                name: 'due_after_days',
                label: t('tariffs.schedule.due'),
                hint: t('tariffs.schedule.due_hint'),
                type: 'number',
                min: 0,
                step: 1,
                defaultValue: '15',
            },
        ],
        save: saveTo(url),
    };
}
