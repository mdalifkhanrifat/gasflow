// The ready-made accounts of a gas vendor (ledger_chart(), V7.75). Amounts
// are debit less credit: below zero is a credit balance.
export interface LedgerAccount {
    purpose:
        | 'cash'
        | 'bank'
        | 'wallet'
        | 'other_money'
        | 'receivable'
        | 'advances'
        | 'gas_sales'
        | 'service_charges'
        | 'installation_income'
        | 'credits_given'
        | 'written_off';
    code: string;
    opening: string;
    debit: string;
    credit: string;
    closing: string;
}

export interface TrialBalance {
    data: { month: string; closed: boolean; accounts: LedgerAccount[] };
    meta: {
        organization: string;
        // The latest first; none without an entry.
        months: string[];
        // The next month to close, once it is over.
        closable: string | null;
        gaps: number;
    };
}

// What an entry was written for.
export type LedgerKind =
    | 'invoice'
    | 'invoice_write_off'
    | 'credit_note'
    | 'payment'
    | 'payment_allocation'
    | 'refund';
