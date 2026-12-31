import { periodsUrl } from '../readings/readings';

// One reconciliation of a period, made and later decided; decided_by is null
// too for someone the reader does not see.
export interface Reconciliation {
    id: number;
    status: string;
    note: string | null;
    made_at: string;
    decided_by: { id: string; name: string } | null;
    decided_at: string | null;
}

interface NamedMeters {
    total: number;
    // The first of them, by the server's limit.
    meters: {
        meter_number: string;
        flat: string | null;
        last_day?: string;
        consumption?: string;
    }[];
}

// The main meter against all others in a period (…/reconciliation, D80-7G).
// With a blocker there are no numbers. missing and ended are the meters
// whose use the numbers lack.
export interface PeriodBalance {
    period_id: number;
    blocker:
        | 'period_not_approved'
        | 'no_main_meter'
        | 'several_main_meters'
        | 'main_not_read'
        | null;
    main_meter: { id: number; meter_number: string } | null;
    main_consumption: string | null;
    submeter_total: string | null;
    variance: string | null;
    // Null when the main meter used nothing.
    variance_percent: string | null;
    tolerance_percent: number;
    within_tolerance: boolean | null;
    // Quantities of the reader's own organization; null unless it was the gas
    // vendor then and the reader may see its receipts.
    supplied: { verified: string; unverified: string } | null;
    reconciliation: Reconciliation | null;
    rejected: Reconciliation[];
    // Before a tenant or meter changed: counted, though in no reading.
    unread_use: NamedMeters;
    missing: NamedMeters;
    ended: NamedMeters;
}

export type Decision = 'accepted' | 'adjusted' | 'rejected';

export const reconciliationUrl = (building: string, period: string): string =>
    `${periodsUrl(building)}/${period}/reconciliation`;
