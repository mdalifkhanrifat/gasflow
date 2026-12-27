import { buildingsUrl, type OccupancyType } from '../buildings/buildings';

// A meter of a building (…/buildings/{building}/meters, D80-7C), with where
// it sits now: placement is null while it sits nowhere, its flat is null
// for a meter of the building itself. Readings are decimal strings.
export interface Meter {
    id: number;
    meter_number: string;
    serial_number: string | null;
    meter_type: string;
    measurement_unit: string;
    meter_factor: string;
    initial_reading: string;
    rollover_max: string | null;
    installed_at: string | null;
    status: string;
    placement: {
        id: number;
        valid_from: string;
        flat: { id: number; code: string } | null;
    } | null;
    created_at: string;
}

export interface MeterPlacement {
    id: number;
    flat: { id: number; code: string } | null;
    valid_from: string;
    valid_to: string | null;
    opening_reading: string | null;
    closing_reading: string | null;
    note: string | null;
}

export const meterEventTypes = [
    'installed',
    'replaced',
    'reset',
    'rollover',
    'verified',
    'fault_reported',
    'removed',
] as const;

export interface MeterEvent {
    id: number;
    event_type: (typeof meterEventTypes)[number];
    event_at: string;
    reading: string | null;
    reason: string | null;
}

// GET …/meters/{meter}/history, both newest first.
export interface MeterHistory {
    placements: MeterPlacement[];
    events: MeterEvent[];
}

// Whom the meter was billed to for a time (GET …/meters/{meter}/handovers,
// newest first, V7.55); a cancelled one stays in the list.
export interface MeterHandover {
    id: number;
    placement_id: number;
    occupancy: {
        id: number;
        occupancy_type: OccupancyType;
        customer: { public_id: string; code: string; name: string } | null;
    } | null;
    valid_from: string;
    valid_to: string | null;
    opening_reading: string;
    closing_reading: string | null;
    note: string | null;
    status: string;
}

// What the sheet of a meter offers to do with it.
export type MeterWork = 'place' | 'end' | 'replace' | 'remove';

// The statuses …/status takes; removed and replaced have their own endpoints.
export const movableMeterStatuses = ['active', 'inactive', 'faulty'];

export const hasEnded = (meter: Pick<Meter, 'status'>): boolean =>
    !movableMeterStatuses.includes(meter.status);

export const metersUrl = (building: string): string =>
    `${buildingsUrl}/${building}/meters`;

// The day after a calendar day, both YYYY-MM-DD.
export const dayAfter = (day: string): string =>
    new Date(Date.parse(day) + 86_400_000).toISOString().slice(0, 10);

// A decimal string without its trailing zeros, as a form shows it.
export const plainNumber = (value: string | null): string =>
    value === null ? '' : String(Number(value));

// The calendar day of a moment (now, when none is given) in a timezone, as
// YYYY-MM-DD: meters are placed on days of their building.
export const dayIn = (timezone: string, moment?: string): string =>
    (moment ? new Date(moment) : new Date()).toLocaleDateString('sv', {
        timeZone: timezone,
    });
