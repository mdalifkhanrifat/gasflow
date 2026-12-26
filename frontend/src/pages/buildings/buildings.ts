// A building as GET /api/v1/buildings lists it (D80-6B): the organization's
// own ones, and those it works in under a grant (owned: false).
export interface Building {
    id: string;
    code: string;
    name: string;
    status: string;
    owned: boolean;
    address: string | null;
    city: string | null;
    district: string | null;
    country_code: string;
    timezone: string;
    currency: string;
    billing_mode: BillingMode;
    utility_account_reference: string | null;
    created_at: string;
}

export const billingModes = [
    'internal_cost_allocation',
    'authorized_meter_billing',
] as const;
export type BillingMode = (typeof billingModes)[number];

export const buildingsUrl = '/api/v1/buildings';

// The API never moves a building back to draft.
export const movableStatuses = ['active', 'suspended', 'archived'];

// A flat as GET /api/v1/buildings/{building}/flats lists it (D80-6C).
export interface Flat {
    id: number;
    code: string;
    floor_label: string | null;
    area_sqft: string | null;
    status: string;
    created_at: string;
}

// An owner of a building as GET …/ownerships lists it (D81-6D): a history,
// newest first; valid_to empty while the owner still holds the share.
export interface Ownership {
    id: number;
    owner_name: string;
    contact_phone: string | null;
    ownership_share: string | null;
    valid_from: string;
    valid_to: string | null;
    created_at: string;
}

// The gas vendor of a building over time (…/vendor-assignments): one active
// at a time, then ended (with valid_to) or cancelled.
export interface VendorAssignment {
    id: number;
    vendor: { public_id: string; name: string };
    agreement_reference: string | null;
    valid_from: string;
    valid_to: string | null;
    status: string;
    created_at: string;
}

// Who lived in or answered for a flat for a time (…/flats/{flat}/occupancies,
// D80-6E), newest first. customer is null where it belongs to another
// organization; an active one is ended (with valid_to) or cancelled.
export const occupancyTypes = [
    'owner',
    'tenant',
    'authorized_contact',
] as const;
export type OccupancyType = (typeof occupancyTypes)[number];

export interface Occupancy {
    id: number;
    customer: { public_id: string; code: string; name: string } | null;
    occupancy_type: OccupancyType;
    is_primary_contact: boolean;
    valid_from: string;
    valid_to: string | null;
    status: string;
    // The meter billed to it now (V7.55); ending the stay needs its last reading.
    meter: {
        id: number;
        meter_number: string;
        status: string;
        billed_from: string;
        opening_reading: string;
    } | null;
    created_at: string;
}

// A stretch of days with no occupancy (meta.vacancies); to is null while the
// flat is still empty.
export interface Vacancy {
    from: string;
    to: string | null;
}

// A pipeline zone of a building (…/pipeline-zones, D80-6F): a part of its
// gas lines that setup tasks are planned by. Its code is unique there.
export interface PipelineZone {
    id: number;
    code: string;
    name: string;
    description: string | null;
    status: string;
    created_at: string;
}

// A setup task of a building (…/setup-tasks, D80-6F): an area of the setup
// catalogue (its name in every language), maybe a zone, maybe someone of the
// organization (by public id). Pending, in progress or blocked is open; the
// database stamps completed_at and completed_by when it is completed.
export const openSetupStatuses = ['pending', 'in_progress', 'blocked'];

export interface SetupArea {
    code: string;
    name: Record<string, string | null> | null;
}

export interface SetupTask {
    id: number;
    title: string;
    area: SetupArea;
    zone: { id: number; code: string; name: string } | null;
    assignee: { id: string; name: string } | null;
    due_date: string | null;
    notes: string | null;
    status: string;
    completed_at: string | null;
    completed_by: { id: string; name: string } | null;
    created_at: string;
}
