import { readJson, writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { buildingsUrl, type Occupancy } from '../buildings/buildings';
import { readingStep } from './meterForms';
import {
    dayIn,
    type Meter,
    type MeterHandover,
    type MeterHistory,
    type MeterPlacement,
    metersUrl,
    plainNumber,
} from './meters';

type Translate = ReturnType<typeof useLocale>['t'];

// The flat a handover is written for: where the meter is, or was last.
export const handoverPlacement = (
    history: MeterHistory,
): MeterPlacement | undefined => history.placements.find(({ flat }) => flat);

// The handovers of a placement that were not cancelled, newest first.
const standingIn = (
    placement: MeterPlacement,
    handovers: readonly MeterHandover[],
): MeterHandover[] =>
    handovers.filter(
        (item) =>
            item.status === 'active' && item.placement_id === placement.id,
    );

// Who of the flat the meter can be billed to next, the primary contact first.
// An occupant who left is offered too, for a cancelled handover written again.
export async function billableOccupants(
    building: string,
    placement: MeterPlacement,
    handovers: readonly MeterHandover[],
): Promise<Occupancy[]> {
    const answer = (await readJson(
        `${buildingsUrl}/${building}/flats/${placement.flat?.id}/occupancies`,
    )) as { data: Occupancy[] };
    const billed = standingIn(placement, handovers).find(
        ({ valid_to }) => valid_to === null,
    )?.occupancy?.id;
    const rank = (row: Occupancy): number =>
        (row.status === 'active' ? 0 : 2) + (row.is_primary_contact ? 0 : 1);
    return answer.data
        .filter(
            (row) =>
                row.occupancy_type !== 'authorized_contact' &&
                row.status !== 'cancelled' &&
                row.id !== billed,
        )
        .sort((a, b) => rank(a) - rank(b));
}

// Bills a meter to one of these occupants (one at least), the first by default.
export function handoverForm(
    t: Translate,
    building: string,
    timezone: string,
    meter: Meter,
    placement: MeterPlacement,
    handovers: readonly MeterHandover[],
    occupants: readonly Occupancy[],
): RecordCreateDefinition {
    const standing = standingIn(placement, handovers);
    const first = occupants[0];

    // The first one starts with the placement, or when the occupant came.
    const start =
        first.valid_from > placement.valid_from
            ? first.valid_from
            : placement.valid_from;
    const over =
        placement.valid_to !== null ||
        occupants.some(({ status }) => status === 'ended');

    return {
        label: t('meters.work.handover'),
        description: `${meter.meter_number} - ${placement.flat?.code}`,
        layout: 'sheet',
        fields: [
            {
                name: 'occupancy_id',
                label: t('meters.occupant'),
                hint: t('meters.occupant_hint'),
                defaultValue: String(first.id),
                options: occupants.map((row) => ({
                    value: String(row.id),
                    label: [
                        row.customer?.name ?? t('occupancy.other_customer'),
                        t(`occupancy.type.${row.occupancy_type}`),
                        ...(row.status === 'ended'
                            ? [
                                  t('meters.occupant_left').replace(
                                      '{day}',
                                      row.valid_to ?? '',
                                  ),
                              ]
                            : []),
                    ].join(' - '),
                })),
            },
            {
                name: 'handed_over_on',
                label: t('meters.handed_over_on'),
                hint: t('meters.handed_over_hint'),
                type: 'date',
                min: placement.valid_from,
                defaultValue: standing.length ? dayIn(timezone) : start,
            },
            {
                name: 'reading',
                label: t('meters.handover_reading'),
                hint: t('meters.handover_reading_hint'),
                type: 'number',
                min: 0,
                step: readingStep,
                defaultValue:
                    !standing.length && start === placement.valid_from
                        ? plainNumber(placement.opening_reading)
                        : '',
            },
            ...(over
                ? [
                      {
                          name: 'closing_reading',
                          label: t('meters.closing_reading'),
                          hint: t('meters.closing_over_hint'),
                          type: 'number' as const,
                          min: 0,
                          step: readingStep,
                          optional: true,
                      },
                  ]
                : []),
            { name: 'note', label: t('meters.note'), optional: true },
        ],
        save: async (values) => {
            await writeJson(
                `${metersUrl(building)}/${meter.id}/handovers`,
                values,
                'POST',
            );
        },
    };
}

// Cancels a handover entered by mistake.
export function cancelHandoverForm(
    t: Translate,
    building: string,
    meter: Meter,
    handover: MeterHandover,
): RecordCreateDefinition {
    return {
        label: t('meters.handover_cancel'),
        description: `${meter.meter_number}: ${t('meters.handover_cancel_final')}`,
        fields: [{ name: 'reason', label: t('meters.reason') }],
        save: async (values) => {
            await writeJson(
                `${metersUrl(building)}/${meter.id}/handovers/${handover.id}/cancellation`,
                values,
            );
        },
    };
}
