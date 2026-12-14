// A customer as GET /api/v1/customers lists it (D80-6C).
export interface Customer {
    id: string;
    customer_code: string;
    full_name: string;
    phone: string | null;
    email: string | null;
    address: string | null;
    preferred_locale: string;
    status: string;
    created_at: string;
}

export const customersUrl = '/api/v1/customers';
