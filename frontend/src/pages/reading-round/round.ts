import { readJson, writeJson } from '@/api/client';
import { readTablePage } from '@/lib/tableQuery';
import { hasEnded } from '../meters/meters';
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

// The period of a building that takes readings now: there is one at most.
export async function collectingPeriod(
    building: string,
): Promise<ReadingPeriod | undefined> {
    const answer = (await readJson(
        `${periodsUrl(building)}?filter[status]=collecting`,
    )) as { data: ReadingPeriod[] };
    return answer.data[0];
}

// Every meter of the period, by flat.
export async function allMeters(url: string): Promise<PeriodMeter[]> {
    const meters: PeriodMeter[] = [];
    for (let page = 1, last = 1; page <= last; page++) {
        const answer = readTablePage(
            await readJson(`${url}/meters?per_page=100&page=${page}`),
            (item) => item as PeriodMeter,
        );
        meters.push(...answer.rows);
        last = answer.lastPage;
    }
    return meters;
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

// Submits the reading of a meter, or one that was sent back again. The key
// makes sending it once more after a lost answer safe.
export async function sendReading(
    url: string,
    item: PeriodMeter,
    details: { reading: string; note: string | null },
    key: string,
): Promise<Reading> {
    const answer = item.reading
        ? // Read at the meter again, so not at the time it was before.
          await writeJson(`${url}/readings/${item.reading.id}`, {
              ...details,
              taken_at: new Date().toISOString(),
          })
        : await writeJson(
              `${url}/readings`,
              { ...details, meter_id: item.meter.id, idempotency_key: key },
              'POST',
          );
    return (answer as { data: Reading }).data;
}

export async function sendPhoto(
    url: string,
    reading: number,
    photo: Blob,
): Promise<void> {
    const data = new FormData();
    data.set('photo', photo, 'meter.jpg');
    await writeJson(`${url}/readings/${reading}/photo`, data, 'POST');
}
