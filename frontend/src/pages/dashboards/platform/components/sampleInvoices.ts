// Sample rows of the platform dashboard, until it reads real ones.
export const sampleInvoices = [
    {
        number: 'INV-2026-1042',
        customer: 'Nusrat Jahan',
        building: 'Lake View Tower',
        flat: 'A-4B',
        due: '2026-11-20',
        total: 2450,
        status: 'issued',
    },
    {
        number: 'INV-2026-1041',
        customer: 'Rahim Ahmed',
        building: 'Green Residency',
        flat: 'B-3A',
        due: '2026-11-20',
        total: 3180,
        status: 'partially_paid',
    },
    {
        number: 'INV-2026-1040',
        customer: 'Imran Kabir',
        building: 'Lake View Tower',
        flat: 'A-4C',
        due: '2026-11-15',
        total: 2120,
        status: 'overdue',
    },
] as const;
