import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { formatDate } from '@/lib/format';
import { readingStep } from '../meters/meterForms';
import { dayAfter, dayIn, plainNumber } from '../meters/meters';
import type {
    PeriodMeter,
    Reading,
    ReadingPeriod,
    ReadingWork,
} from './readings';

type Locale = ReturnType<typeof useLocale>;
type Fields = RecordCreateDefinition['fields'];

// This minute on a timezone's clock, as a datetime-local input holds it.
const minuteIn = (timezone: string): string =>
    new Date()
        .toLocaleString('sv', { timeZone: timezone })
        .slice(0, 16)
        .replace(' ', 'T');

// Opens the period after `previous`; the first one names its own first day.
export function openPeriodForm(
    { t, locale }: Locale,
    url: string,
    timezone: string,
    previous: ReadingPeriod | undefined,
    opened: (period: ReadingPeriod) => void,
): RecordCreateDefinition {
    return {
        label: t('readings.open_period'),
        description: previous
            ? t('readings.starts_after').replace(
                  '{day}',
                  formatDate(dayAfter(previous.ends_on), locale.value, true),
              )
            : t('readings.first_period'),
        fields: [
            ...(previous
                ? []
                : [
                      {
                          name: 'starts_on',
                          label: t('readings.starts_on'),
                          type: 'date' as const,
                          defaultValue: dayIn(timezone).slice(0, 8) + '01',
                      },
                  ]),
            {
                name: 'ends_on',
                label: t('readings.ends_on'),
                hint: t('readings.ends_on_hint'),
                type: 'date',
                optional: true,
            },
        ],
        save: async (values) => {
            const answer = (await writeJson(url, values, 'POST')) as {
                data: ReadingPeriod;
            };
            opened(answer.data);
        },
    };
}

// Moves a period to one of these statuses (one at least).
export function movePeriodForm(
    { t }: Locale,
    url: string,
    name: string,
    moves: readonly { code: string; label: string }[],
): RecordCreateDefinition {
    return {
        label: t('readings.move_period'),
        description: name,
        fields: [
            {
                name: 'status',
                label: t('module.new_status'),
                defaultValue: moves[0]?.code,
                options: moves.map(({ code, label }) => ({
                    value: code,
                    label,
                })),
            },
            {
                name: 'reason',
                label: t('meters.reason'),
                hint: t('readings.move_reason_hint'),
                optional: true,
            },
        ],
        save: async (values) => {
            await writeJson(`${url}/status`, values);
        },
    };
}

// The form of one piece of work on the reading of a meter; url is that of
// the period's readings. Only `submit` works without a reading.
export function readingForm(
    { t }: Locale,
    work: ReadingWork,
    url: string,
    timezone: string,
    { meter, flat }: PeriodMeter,
    reading?: Reading,
): RecordCreateDefinition {
    const one = `${url}/${reading?.id}`;
    // Sent again after a lost answer, it gives the reading already made.
    const key = crypto.randomUUID();
    const form = {
        label: t(`readings.work.${work}`),
        description: `${meter.meter_number} - ${flat?.code ?? t('meters.building_itself')}`,
    };
    const value: Fields[number] = {
        name: 'reading',
        label: t('meters.reading'),
        hint: reading
            ? t('readings.previous_hint').replace(
                  '{reading}',
                  plainNumber(reading.previous_reading),
              )
            : undefined,
        type: 'number',
        min: 0,
        step: readingStep,
        defaultValue: plainNumber(reading?.current_reading ?? null),
    };
    const takenAgain: Fields[number] = {
        name: 'taken_at',
        label: t('readings.taken_at'),
        hint: t('readings.taken_at_kept'),
        type: 'datetime-local',
        optional: true,
    };
    const note: Fields[number] = {
        name: 'note',
        label: t('meters.note'),
        defaultValue: reading?.note ?? '',
        optional: true,
    };
    const reason: Fields[number] = {
        name: 'reason',
        label: t('meters.reason'),
    };

    switch (work) {
        case 'submit':
            return {
                ...form,
                fields: [
                    value,
                    {
                        name: 'taken_at',
                        label: t('readings.taken_at'),
                        hint: t('readings.taken_at_hint'),
                        type: 'datetime-local',
                        defaultValue: minuteIn(timezone),
                    },
                    note,
                ],
                save: async (values) => {
                    await writeJson(
                        url,
                        { ...values, meter_id: meter.id, idempotency_key: key },
                        'POST',
                    );
                },
            };
        case 'resubmit':
            return {
                ...form,
                fields: [value, takenAgain, note],
                save: async (values) => {
                    // A note left out stays; one emptied here is cleared.
                    await writeJson(one, { note: null, ...values });
                },
            };
        case 'correct':
            return {
                ...form,
                fields: [value, takenAgain, reason],
                save: async (values) => {
                    await writeJson(
                        `${one}/correction`,
                        { ...values, idempotency_key: key },
                        'POST',
                    );
                },
            };
        case 'send_back':
        case 'reject':
            return {
                ...form,
                fields: [reason],
                save: async (values) => {
                    await writeJson(`${one}/decision`, {
                        ...values,
                        decision:
                            work === 'reject'
                                ? 'rejected'
                                : 'correction_requested',
                    });
                },
            };
    }
}
