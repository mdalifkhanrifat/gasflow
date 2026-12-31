import { buildingsUrl } from '../buildings/buildings';

// The gas its vendor bought for a building (…/gas-supply-receipts, D80-7G).
// The costs are null for whoever may not see them, recorded_by too for
// someone the reader does not see.
export interface SupplyReceipt {
    id: number;
    supply_no: string;
    supplier_name: string;
    supplier_reference: string | null;
    supply_date: string;
    quantity: string;
    unit_cost: string | null;
    total_cost: string | null;
    notes: string | null;
    status: string;
    recorded_by: { id: string; name: string } | null;
}

export type SupplyWork = 'edit' | 'record' | 'verify' | 'cancel';

export const supplyUrl = (building: string): string =>
    `${buildingsUrl}/${building}/gas-supply-receipts`;
