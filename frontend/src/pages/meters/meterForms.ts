import { readJson, writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { buildingsUrl, type Flat } from '../buildings/buildings';
import {
    dayAfter,
    dayIn,
    type Meter,
    type MeterHistory,
    type MeterWork,
    metersUrl,
    plainNumber,
} from './meters';

type Translate = ReturnType<typeof useLocale>['t'];
type Fields = RecordCreateDefinition['fields'];

export const readingStep = 0.000001;

// What a meter measures with: a new meter's, or the given one's. prefix is
// for a form that holds more than the meter ("meter.").
export function meterFields(t: Translate, row?: Meter, prefix = ''): Fields {
    return [
        {
            name: `${prefix}meter_number`,
            label: t('meters.number'),
            defaultValue: prefix ? '' : row?.meter_number,
        },
        {
            name: `${prefix}serial_number`,
            label: t('meters.serial'),
            defaultValue: prefix ? '' : (row?.serial_number ?? ''),
            optional: true,
        },
        {
            name: `${prefix}measurement_unit`,
            label: t('meters.unit'),
            defaultValue: row?.measurement_unit ?? 'm3',
            options: [{ value: 'm3', label: t('meters.unit.m3') }],
        },
        {
            name: `${prefix}meter_factor`,
            label: t('meters.factor'),
            hint: t('meters.factor_hint'),
            type: 'number',
            min: readingStep,
            step: readingStep,
            defaultValue: plainNumber(row?.meter_factor ?? '1'),
        },
        {
            name: `${prefix}initial_reading`,
            label: t('meters.initial_reading'),
            hint: t('meters.fixed_hint'),
            type: 'number',
            min: 0,
            step: readingStep,
            defaultValue: prefix
                ? '0'
                : plainNumber(row?.initial_reading ?? '0'),
        },
        {
            name: `${prefix}rollover_max`,
            label: t('meters.rollover'),
            hint: t('meters.rollover_hint'),
            type: 'number',
            min: 0,
            step: readingStep,
            defaultValue: plainNumber(row?.rollover_max ?? null),
            optional: true,
        },
    ];
}

// The flats of the building, as the user searches them; a meter that is not
// a flat's own may also sit in the building itself.
function flatSearch(t: Translate, building: string, meter: Meter) {
    return async (
        text: string,
    ): Promise<{ value: string; label: string }[]> => {
        const query = new URLSearchParams({ per_page: '25' });
        if (text) {
            query.set('search', text);
        }
        const payload = (await readJson(
            `${buildingsUrl}/${building}/flats?${query}`,
        )) as { data: Flat[] };
        const flats = payload.data.map((flat) => ({
            value: String(flat.id),
            label: flat.code,
        }));
        return meter.meter_type === 'sub_meter'
            ? flats
            : [{ value: '', label: t('meters.building_itself') }, ...flats];
    };
}

// The form of one piece of work on a meter, saving to its own endpoint.
export function workForm(
    t: Translate,
    work: MeterWork,
    building: string,
    timezone: string,
    meter: Meter,
    history: MeterHistory,
): RecordCreateDefinition {
    const url = `${metersUrl(building)}/${meter.id}`;
    const today = dayIn(timezone);
    const since = meter.placement?.valid_from;
    // Without its last reading only a faulty meter leaves its place, with a reason.
    const faulty = meter.status === 'faulty';
    const closing: Fields = [
        {
            name: 'closing_reading',
            label: t('meters.closing_reading'),
            hint: faulty ? t('meters.closing_faulty_hint') : undefined,
            type: 'number',
            min: 0,
            step: readingStep,
            optional: faulty,
        },
        { name: 'reason', label: t('meters.reason'), optional: true },
    ];
    const form = {
        label: t(`meters.work.${work}`),
        layout: 'sheet' as const,
    };

    switch (work) {
        case 'place':
            return {
                ...form,
                description: meter.meter_number,
                fields: [
                    ...(meter.meter_type === 'main'
                        ? []
                        : [
                              {
                                  name: 'flat_id',
                                  label: t('flats.code'),
                                  search: flatSearch(t, building, meter),
                                  optional: meter.meter_type !== 'sub_meter',
                              },
                          ]),
                    {
                        name: 'valid_from',
                        label: t('ownership.valid_from'),
                        type: 'date',
                        defaultValue: today,
                    },
                    {
                        name: 'opening_reading',
                        label: t('meters.opening_reading'),
                        type: 'number',
                        min: 0,
                        step: readingStep,
                        // Where it stopped in its last place.
                        defaultValue: plainNumber(
                            history.placements[0]?.closing_reading ??
                                meter.initial_reading,
                        ),
                    },
                ],
                save: async (values) => {
                    await writeJson(`${url}/assignments`, values, 'POST');
                },
            };
        case 'end':
            return {
                ...form,
                description: meter.meter_number,
                fields: [
                    {
                        name: 'valid_to',
                        label: t('meters.last_day'),
                        type: 'date',
                        min: since,
                        defaultValue: today,
                    },
                    ...closing,
                ],
                save: async (values) => {
                    await writeJson(
                        `${url}/assignments/${meter.placement?.id}/end`,
                        values,
                    );
                },
            };
        case 'remove':
            return {
                ...form,
                description: `${meter.meter_number}: ${t('meters.remove_final')}`,
                fields: [
                    {
                        name: 'removed_on',
                        label: t('meters.removed_on'),
                        type: 'date',
                        min: since,
                        defaultValue: today,
                    },
                    ...closing,
                ],
                save: async (values) => {
                    await writeJson(`${url}/removal`, values);
                },
            };
        case 'replace':
            return {
                ...form,
                description: `${meter.meter_number}: ${t('meters.replace_final')}`,
                fields: [
                    {
                        name: 'replaced_on',
                        label: t('meters.replaced_on'),
                        hint: t('meters.replaced_on_hint'),
                        type: 'date',
                        min: since && dayAfter(since),
                        defaultValue: today,
                    },
                    ...closing,
                    ...meterFields(t, meter, 'meter.').map((field) => ({
                        ...field,
                        label: t('meters.new_meter').replace(
                            '{field}',
                            field.label,
                        ),
                    })),
                ],
                save: async (values) => {
                    const old: Record<string, string> = {};
                    const next: Record<string, string> = {};
                    for (const [name, value] of Object.entries(values)) {
                        if (name.startsWith('meter.')) {
                            next[name.slice('meter.'.length)] = value;
                        } else {
                            old[name] = value;
                        }
                    }
                    await writeJson(
                        `${url}/replacement`,
                        { ...old, meter: next },
                        'POST',
                    );
                },
            };
    }
}
