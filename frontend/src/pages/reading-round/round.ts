import { ApiError, clockOffset, readJson, serverTime } from '@/api/client';
import { useUnsent } from '@/composables/useUnsent';
import {
    dropRound,
    type Round,
    type RoundMeter,
    type Unsent,
} from '@/lib/phoneWork';
import { readTablePage } from '@/lib/tableQuery';
import { type Building, buildingsUrl } from '../buildings/buildings';
import { dayIn, hasEnded } from '../meters/meters';
import {
    type PeriodMeter,
    periodsUrl,
    type Reading,
    type ReadingPeriod,
} from '../readings/readings';

export const isReturned = (item: PeriodMeter): boolean =>
    item.reading?.status === 'correction_requested';

// Whether the meter still asks for a reading.
export const isOpen = (item: PeriodMeter): boolean =>
    !hasEnded(item.meter) && (!item.reading || isReturned(item));

// Whether its meters are read today, by the server's clock.
export function isReadToday({ period, timezone }: Round): boolean {
    const today = dayIn(timezone, serverTime().toISOString());
    return (
        today >= period.reading_days.first && today <= period.reading_days.last
    );
}

// The period of a building that takes readings now: there is one at most.
async function collectingPeriod(
    building: string,
): Promise<ReadingPeriod | undefined> {
    const answer = (await readJson(
        `${periodsUrl(building)}?filter[status]=collecting`,
    )) as { data: ReadingPeriod[] };
    return answer.data[0];
}

// Every meter of the period, by flat.
async function allMeters(url: string): Promise<RoundMeter[]> {
    const meters: RoundMeter[] = [];
    for (let page = 1, last = 1; page <= last; page++) {
        const answer = readTablePage(
            await readJson(`${url}/meters?per_page=100&page=${page}`),
            (item) => item as PeriodMeter,
        );
        meters.push(...answer.rows);
        last = answer.lastPage;
    }
    await Promise.all(
        meters.filter(isReturned).map(async (item) => {
            item.returned = await whyReturned(`${url}/readings`, item);
        }),
    );
    return meters;
}

async function whyReturned(
    url: string,
    item: PeriodMeter,
): Promise<RoundMeter['returned']> {
    try {
        const { data } = (await readJson(`${url}/${item.reading?.id}`)) as {
            data: Reading;
        };
        return {
            note: data.note ?? '',
            reason:
                data.decisions.findLast(
                    ({ decision }) => decision === 'correction_requested',
                )?.reason ?? '',
        };
    } catch {
        // It can be read again without the reason.
        return undefined;
    }
}

// The round of a building as the server has it now; undefined when no period collects readings.
export async function fetchRound(
    user: string,
    building: string,
): Promise<Round | undefined> {
    try {
        const [answer, period] = await Promise.all([
            readJson(`${buildingsUrl}/${building}`),
            collectingPeriod(building),
        ]);
        if (!period) {
            await dropRound(user, building).catch(() => undefined);
            return undefined;
        }
        const { id, code, name, timezone } = (answer as { data: Building })
            .data;
        return {
            user,
            building: { id, code, name },
            timezone,
            period,
            meters: await allMeters(`${periodsUrl(building)}/${period.id}`),
            seen_at: serverTime().toISOString(),
            clock: clockOffset(),
        };
    } catch (error) {
        if (error instanceof ApiError && [403, 404].includes(error.status)) {
            await dropRound(user, building).catch(() => undefined);
        }
        throw error;
    }
}

// "১২৩৪.৫" and "1234.5" alike as "1234.5"; null when it is no reading.
export function readingValue(text: string): string | null {
    const digits = text
        .replace(/[০-৯]/g, (digit) =>
            String(digit.charCodeAt(0) - '০'.charCodeAt(0)),
        )
        .replace(/\s/g, '');
    return /^\d{1,13}(\.\d{1,6})?$/.test(digits) ? digits : null;
}

// Writes a reading down on this phone, in the place of one not sent yet. The
// time is now: whoever changes a reading looks at the meter again.
export async function writeDown(
    round: Round,
    organization: string,
    item: RoundMeter,
    details: Pick<Unsent, 'reading' | 'note' | 'photo'>,
    insteadOf?: Unsent,
): Promise<Unsent> {
    const written: Unsent = {
        ...details,
        id: crypto.randomUUID(),
        user: round.user,
        organization,
        building: round.building,
        period: round.period.id,
        placement: item.placement_id,
        meter: { id: item.meter.id, number: item.meter.meter_number },
        flat: item.flat?.code ?? null,
        taken_at: serverTime().toISOString(),
        resubmits: isReturned(item) ? (item.reading?.id ?? null) : null,
        tried: false,
        earlier: insteadOf?.tried
            ? { reading: insteadOf.reading, taken_at: insteadOf.taken_at }
            : insteadOf?.earlier,
        sent: null,
        refusal: '',
    };
    await useUnsent().put(written, insteadOf?.id);
    return written;
}
