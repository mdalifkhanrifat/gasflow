import type { Locale } from '@/composables/useLocale';
import { formatDate, formatMonth } from '@/lib/format';
import { buildingsUrl } from '../buildings/buildings';
import type { Meter } from '../meters/meters';

// A reading period of a building (…/buildings/{building}/reading-periods,
// D80-7E); its days are calendar days of the building.
export interface ReadingPeriod {
    id: number;
    year: number;
    month: number;
    starts_on: string;
    ends_on: string;
    status: string;
    // The first and last day on which its meters are read.
    reading_days: { first: string; last: string };
}

// "Dec 2026 (1 Dec 2026 – 31 Dec 2026)": its month and its days.
export function periodName(
    period: Pick<ReadingPeriod, 'year' | 'month' | 'starts_on' | 'ends_on'>,
    locale: Locale,
): string {
    const month = `${period.year}-${String(period.month).padStart(2, '0')}`;
    const [first, last] = [period.starts_on, period.ends_on].map((day) =>
        formatDate(day, locale, true),
    );
    return `${formatMonth(month, locale)} (${first} – ${last})`;
}

// How far the reading of a period is (meta.meters of one period).
export interface ReadingProgress {
    expected: number;
    read: number;
    missing: number;
    undecided: number;
}

type ReadMeter = Pick<Meter, 'id' | 'meter_number' | 'meter_type' | 'status'>;

export const readingStates = ['missing', 'undecided', 'approved'] as const;

// A meter to read in a period (…/reading-periods/{period}/meters) with its
// reading there; flat is null for a meter of the building itself.
export interface PeriodMeter {
    placement_id: number;
    meter: ReadMeter;
    flat: { id: number; code: string } | null;
    state: (typeof readingStates)[number];
    // The reading the one of the period follows, and the highest the meter
    // shows before it starts again at 0.
    last_reading: string;
    rollover_max: string | null;
    reading: {
        id: number;
        status: string;
        previous_reading: string;
        current_reading: string;
        consumption: string;
        taken_at: string;
        has_photo: boolean;
    } | null;
}

// Null for someone the reader does not see.
type Person = { id: string; name: string } | null;

// One reading (…/readings/{reading}). Its corrections say what took its
// place once it is superseded.
export interface Reading {
    id: number;
    meter: ReadMeter;
    flat: { id: number; code: string } | null;
    status: string;
    previous_reading: string;
    current_reading: string;
    meter_factor: string;
    consumption: string;
    rolled_over: boolean;
    taken_at: string;
    note: string | null;
    photo: {
        mime_type: string;
        size_bytes: number;
        uploaded_at: string;
    } | null;
    submitted_by: Person;
    submitted_at: string;
    decisions: {
        decision: 'approved' | 'rejected' | 'correction_requested';
        reason: string | null;
        decided_by: Person;
        decided_at: string;
    }[];
    // The reading it was made to correct, and why.
    replaces: {
        id: number;
        current_reading: string;
        consumption: string;
        reason: string | null;
        corrected_by: Person;
        corrected_at: string;
    } | null;
    corrections: {
        reason: string;
        current_reading: string;
        consumption: string;
        corrected_by: Person;
        corrected_at: string;
    }[];
}

// What the sheet of a meter opens a form for.
export type ReadingWork =
    | 'submit'
    | 'resubmit'
    | 'send_back'
    | 'reject'
    | 'correct';

// The moves of a period that need more than reading_period.manage.
export const periodMovePermissions: Readonly<
    Record<string, string | undefined>
> = {
    approved: 'reading_period.approve',
    locked: 'reading_period.lock',
    cancelled: 'reading_period.cancel',
};

// The next period opens once the one before is one of these.
export const settledPeriods = ['approved', 'locked'];

export const periodsUrl = (building: string): string =>
    `${buildingsUrl}/${building}/reading-periods`;
