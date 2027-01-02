// What GET /api/v1/dashboard answers; a part is null for who does not read it.
export type WaitingKind =
    | 'overdue'
    | 'readings_late'
    | 'readings_review'
    | 'supply_changes'
    | 'bills'
    | 'disputes'
    | 'refunds';
export type BillStatus = 'paid' | 'partially_paid' | 'issued' | 'overdue';

export interface MonthMoney {
    month: string;
    billed: string;
    collected: string;
}
export interface RecentBill {
    id: string;
    number: string;
    customer: string;
    flat: string | null;
    building: { id: string; name: string };
    total: string;
    due_at: string | null;
    status: string;
}
// How many wait in a building.
export interface Waiting {
    kind: WaitingKind;
    count: number;
    building: { id: string; name: string };
}
export interface Dashboard {
    places: { buildings: number; meters: number } | null;
    money: {
        collected: string;
        due: string;
        overdue: string;
        // The earliest first; the last is this month.
        months: MonthMoney[];
        statuses: Record<BillStatus, number>;
        recent: RecentBill[];
    } | null;
    attention: {
        total: number;
        items: Waiting[];
    } | null;
    platform: {
        organizations: number;
        subscriptions: number;
        ending: number;
        unpaid: number;
        // The day GasFlow stops, when its license ends within a month.
        license_ends: string | null;
    } | null;
}
