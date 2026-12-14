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
