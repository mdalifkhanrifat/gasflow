import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { buildingsUrl } from '../buildings/buildings';
import type { Meter } from '../meters/meters';

type Locale = ReturnType<typeof useLocale>;

// Other gas in a building from a day on (…/supply-changes, Phase 8D), with
// what the meters showed at the start of that day. Its people are null for a
// reader who does not see them.
export interface SupplyChange {
    id: number;
    effective_on: string;
    reason: (typeof changeReasons)[number];
    // The gas company since that day; null: the one before.
    supplier_name: string | null;
    vendor: { public_id: string | null; name: string | null };
    notes: string | null;
    status: string;
    readings: {
        meter_id: number;
        meter_number: string;
        meter_type: string;
        reading: string;
    }[];
    recorded_by: { id: string; name: string } | null;
    verified_by: { id: string; name: string } | null;
}

export const changeReasons = [
    'supply_exhausted',
    'vendor_changed',
    'price_changed',
    'supply_started',
    'other',
] as const;

export const changesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/supply-changes`;

// Asks the reading of every main meter given; vendors are those to choose
// from, none for someone who may not change the vendor; suppliers the gas
// companies named before. The server lets a new
// vendor into the building in the same step.
export function changeForm(
    { t }: Locale,
    url: string,
    today: string,
    meters: readonly Meter[],
    vendors: readonly { public_id: string; name: string }[],
    suppliers: readonly string[],
): RecordCreateDefinition {
    return {
        label: t('supply_change.add'),
        description: t('supply_change.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'effective_on',
                label: t('supply_change.day'),
                hint: t('supply_change.day_hint'),
                type: 'date',
                defaultValue: today,
            },
            {
                name: 'reason',
                label: t('meters.reason'),
                defaultValue: changeReasons[0],
                options: changeReasons.map((reason) => ({
                    value: reason,
                    label: t(`supply_change.reason.${reason}`),
                })),
            },
            {
                name: 'supplier_name',
                label: t('supply_change.supplier'),
                hint: t('supply_change.supplier_hint'),
                suggestions: suppliers,
                optional: true,
            },
            ...(vendors.length
                ? [
                      {
                          name: 'vendor',
                          label: t('supply_change.new_vendor'),
                          hint: t('supply_change.vendor_hint'),
                          optional: true,
                          options: [
                              {
                                  value: '',
                                  label: t('supply_change.same_vendor'),
                              },
                              ...vendors.map((vendor) => ({
                                  value: vendor.public_id,
                                  label: vendor.name,
                              })),
                          ],
                      },
                      {
                          name: 'agreement_reference',
                          label: t('ownership.agreement'),
                          hint: t('supply_change.agreement_hint'),
                          optional: true,
                      },
                  ]
                : []),
            // Named as the server names their errors.
            ...meters.map((meter, index) => ({
                name: `readings.${index}.reading`,
                label: t('supply_change.main_reading').replace(
                    '{meter}',
                    meter.meter_number,
                ),
                hint: t('supply_change.reading_hint'),
                type: 'number' as const,
                min: 0,
                step: 0.001,
            })),
            {
                name: 'notes',
                label: t('meters.note'),
                optional: true,
                long: 500,
            },
        ],
        save: async (values) => {
            await writeJson(
                url,
                {
                    effective_on: values.effective_on,
                    reason: values.reason,
                    supplier_name: values.supplier_name,
                    vendor: values.vendor,
                    agreement_reference: values.vendor
                        ? values.agreement_reference
                        : undefined,
                    notes: values.notes,
                    readings: meters.map((meter, index) => ({
                        meter_id: meter.id,
                        reading: values[`readings.${index}.reading`],
                    })),
                },
                'POST',
            );
        },
    };
}

export function cancelChangeForm(
    { t }: Locale,
    url: string,
    change: SupplyChange,
): RecordCreateDefinition {
    return {
        label: t('supply_change.cancel'),
        description: t('supply_change.cancel_hint'),
        fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
        save: async (values) => {
            await writeJson(`${url}/${change.id}/status`, {
                ...values,
                status: 'cancelled',
            });
        },
    };
}
