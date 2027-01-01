import {
    onMounted,
    ref,
    toValue,
    watchEffect,
    type MaybeRefOrGetter,
} from 'vue';
import { readJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { type Building, buildingsUrl } from '../buildings/buildings';
import { dayIn } from '../meters/meters';

// What a building's gas costs (Phase 8A): rates (…/tariffs), what is added to
// the bills (…/charge-rules) and how often it is billed (…/billing-settings).
// The lists say whether the user drafts (meta.manages) and approves
// (meta.decides); the server checks each again.
export interface PriceRow {
    id: number;
    name: string;
    effective_from: string;
    effective_to: string | null;
    status: string;
}

export interface Rate extends PriceRow {
    version_no: number;
    unit: string;
    rate: string;
    approval_reference: string | null;
    approved_by: { id: string; name: string } | null;
    approved_at: string | null;
}

export const calculations = [
    'fixed_per_invoice',
    'per_unit',
    'percentage',
] as const;

export interface Charge extends PriceRow {
    charge_code: string;
    calculation_type: (typeof calculations)[number];
    amount: string;
}

export const frequencies = ['monthly', 'semi_monthly', 'off'] as const;

export interface Schedule {
    id: number;
    effective_from: string;
    frequency: (typeof frequencies)[number];
    cycle_start_day: number;
    second_start_day: number | null;
    due_after_days: number;
}

export interface Fact {
    label: string;
    value: string;
}

export const pricesUrl = (
    building: string,
    list: 'tariffs' | 'charge-rules' | 'billing-settings',
): string => `${buildingsUrl}/${building}/${list}`;

// Approved prices; a draft or a withdrawn one prices no day.
export const isRunning = (row: PriceRow): boolean =>
    ['approved', 'active'].includes(row.status);

// Where a day lies against a price's days, both ends included.
export const whenOn = (
    day: string,
    from: string,
    to: string | null,
): 'later' | 'over' | 'now' =>
    day < from ? 'later' : to !== null && day > to ? 'over' : 'now';

// The building of the three pages, its day today, and the page's title.
export function usePricedBuilding(
    building: string,
    title: MaybeRefOrGetter<string>,
) {
    const { t } = useLocale();
    const record = ref<Building>();
    const today = (): string => dayIn(record.value?.timezone ?? 'Asia/Dhaka');

    watchEffect(() => {
        document.title = [toValue(title), record.value?.name, 'GasFlow']
            .filter(Boolean)
            .join(' - ');
    });

    onMounted(async () => {
        try {
            const answer = (await readJson(`${buildingsUrl}/${building}`)) as {
                data: Building;
            };
            record.value = answer.data;
        } catch {
            // The list below says that the building cannot be opened.
        }
    });

    const whenLabel = (from: string, to: string | null): string =>
        t(`tariffs.when.${whenOn(today(), from, to)}`);

    return { record, today, whenLabel };
}
