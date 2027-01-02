// An account with a payment provider, as /api/v1/tenancy/payment-gateways
// gives it. Its secrets never come back, only their names.
export interface Gateway {
    provider: 'sslcommerz' | 'bkash';
    name: string;
    secrets: (
        | 'store_password'
        | 'app_key'
        | 'app_secret'
        | 'username'
        | 'password'
    )[];
    saved: boolean;
    identifier: string | null;
    active: boolean;
}

export const gatewaysUrl = '/api/v1/tenancy/payment-gateways';
