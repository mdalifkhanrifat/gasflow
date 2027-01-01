import { computed, ref, shallowRef, type ComputedRef } from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { SearchOption } from '@/components/app/forms/SearchSelect.vue';
import { useLocale } from '@/composables/useLocale';
import { formatMoney } from '@/lib/format';
import { buildingsUrl } from '../../buildings/buildings';
import { textIn } from '../../plans/plans';
import {
    type PaymentMethod,
    paymentMethods,
} from '../../saas-invoices/saasInvoices';
import { type Invoice, invoicesUrl } from '../billing';

// Money a gas vendor received from a customer (Phase 9C), with what of it is
// on bills (allocated) and what is left as an advance (unallocated). One
// payment alone also has those bills.
export interface Payment {
    id: string;
    payment_no: string;
    vendor: string | null;
    customer: { id: number; name: string | null };
    amount: string;
    currency: string;
    method: string;
    reference: string | null;
    received_at: string | null;
    received_by: { id: string; name: string } | null;
    notes: string | null;
    status: string;
    allocated: string;
    unallocated: string;
    refunds?: Refund[];
    allocations?: {
        // One of the two: a bill, or an installment that no bill takes.
        invoice: { id: string; invoice_no: string } | null;
        installment: { id: number; no: number; agreement_no: string } | null;
        amount: string;
        status: string;
    }[];
}

// Money of a payment given back (Phase 9D): asked for, approved, given. In the
// list of a building it names its payment.
export interface Refund {
    id: number;
    refund_no: string;
    payment?: { id: string; payment_no: string; customer: string | null };
    amount: string;
    reason: string;
    status: string;
    created_by: { id: string; name: string } | null;
    created_at: string;
    approved_by: { id: string; name: string } | null;
    approved_at: string | null;
    method: string | null;
    reference: string | null;
    given_at: string | null;
}

export const paymentsUrl = (building: string): string =>
    `${buildingsUrl}/${building}/payments`;

export const refundsUrl = (building: string): string =>
    `${buildingsUrl}/${building}/refunds`;

// The names of the payment methods; the code until they are read.
export function usePaymentMethods() {
    const { locale } = useLocale();
    const methods = shallowRef<PaymentMethod[]>([]);
    paymentMethods()
        .then((list) => (methods.value = list))
        .catch(() => {});
    const methodName = (code: string): string => {
        const method = methods.value.find((one) => one.code === code);
        return method ? textIn(method.name, locale.value) : code;
    };
    return { methods, methodName };
}

// Customers are found by their bills: their own records belong to the
// building's organization.
async function billedCustomers(
    building: string,
    text: string,
): Promise<SearchOption[]> {
    const query = new URLSearchParams({
        per_page: '50',
        'filter[status]': 'issued,partially_paid,overdue,paid',
    });
    if (text) {
        query.set('search', text);
    }
    const { data } = (await readJson(`${invoicesUrl(building)}?${query}`)) as {
        data: Invoice[];
    };
    const found = new Map<number, SearchOption>();
    for (const { customer_id, customer, flat } of data) {
        if (!found.has(customer_id)) {
            found.set(customer_id, {
                value: String(customer_id),
                label: [customer, flat].filter(Boolean).join(' · '),
            });
        }
    }
    return [...found.values()];
}

interface PaymentFormOptions {
    building: string;
    today: () => string;
    // Opens the receipt of the new payment.
    received: (payment: Payment) => void;
    // Money for the customer of this account, or of this bill.
    customer?: () => { id: number; name: string } | undefined;
    bill?: () => Invoice | undefined;
    // Or for the installments of an agreement that no bill takes.
    agreement?: () =>
        | { id: number; customer: string; owed: number }
        | undefined;
}

// The form that records a payment. The server asks once about the same
// amount of the same customer on the same day: the form then has a field to
// say that it is another payment.
export function usePaymentForm(options: PaymentFormOptions): {
    form: ComputedRef<RecordCreateDefinition>;
    reset: () => void;
} {
    const { t, locale } = useLocale();
    const { methods } = usePaymentMethods();
    const repeated = ref(false);

    const form = computed<RecordCreateDefinition>(() => {
        const bill = options.bill?.();
        const agreement = options.agreement?.();
        const customer =
            options.customer?.() ??
            (bill && { id: bill.customer_id, name: bill.customer });
        return {
            label: t('payment.add'),
            layout: 'sheet',
            description: agreement
                ? t('payment.add_installments').replace(
                      '{customer}',
                      agreement.customer,
                  )
                : customer
                  ? t('payment.add_for').replace('{customer}', customer.name)
                  : t('payment.add_hint'),
            fields: [
                ...(customer || agreement
                    ? []
                    : [
                          {
                              name: 'customer_id',
                              label: t('module.customer'),
                              hint: t('payment.customer_hint'),
                              search: (text: string) =>
                                  billedCustomers(options.building, text),
                          },
                      ]),
                {
                    name: 'amount',
                    label: t('credit.amount'),
                    hint:
                        bill || agreement
                            ? t('credit.due').replace(
                                  '{amount}',
                                  formatMoney(
                                      agreement?.owed ?? Number(bill?.due ?? 0),
                                      locale.value,
                                      bill?.currency,
                                  ),
                              )
                            : undefined,
                    type: 'number' as const,
                    min: 0.01,
                    step: 0.01,
                },
                {
                    name: 'received_on',
                    label: t('payment.day'),
                    type: 'date' as const,
                    defaultValue: options.today(),
                },
                {
                    name: 'method',
                    label: t('payment.method'),
                    defaultValue: 'cash',
                    options: methods.value.map(({ code, name }) => ({
                        value: code,
                        label: textIn(name, locale.value),
                    })),
                },
                {
                    name: 'reference',
                    label: t('payment.reference'),
                    hint: t('payment.reference_hint'),
                    optional: true,
                },
                ...(bill
                    ? [
                          {
                              name: 'settles',
                              label: t('payment.settles'),
                              defaultValue: 'oldest',
                              options: [
                                  {
                                      value: 'oldest',
                                      label: t('payment.settles_oldest'),
                                  },
                                  {
                                      value: 'this',
                                      label: t('payment.settles_this'),
                                  },
                              ],
                          },
                      ]
                    : []),
                {
                    name: 'notes',
                    label: t('payment.notes'),
                    long: 500,
                    optional: true,
                },
                ...(repeated.value
                    ? [
                          {
                              name: 'repeated',
                              label: t('payment.repeated'),
                              options: [
                                  {
                                      value: '1',
                                      label: t('payment.repeated_yes'),
                                  },
                              ],
                          },
                      ]
                    : []),
            ],
            save: async ({ settles, ...values }) => {
                try {
                    const answer = (await writeJson(
                        paymentsUrl(options.building),
                        {
                            ...(customer && { customer_id: customer.id }),
                            ...(agreement && { agreement_id: agreement.id }),
                            ...values,
                            // What the bill does not take stays as an advance.
                            ...(bill &&
                                settles === 'this' && {
                                    allocations: [
                                        {
                                            invoice: bill.id,
                                            amount: Math.min(
                                                Number(values.amount),
                                                Number(bill.due ?? 0),
                                            ).toFixed(2),
                                        },
                                    ],
                                }),
                        },
                        'POST',
                    )) as { data: Payment };
                    options.received(answer.data);
                } catch (error) {
                    repeated.value =
                        error instanceof ApiValidationError &&
                        'repeated' in error.errors;
                    throw error;
                }
            },
        };
    });

    return { form, reset: () => (repeated.value = false) };
}

export function reverseForm(
    t: ReturnType<typeof useLocale>['t'],
    building: string,
    payment: Payment,
    reversed: (payment: Payment) => void,
): RecordCreateDefinition {
    return {
        label: t('payment.reverse'),
        description: `${payment.payment_no}. ${t('payment.reverse_hint')}`,
        fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
        save: async (values) => {
            const answer = (await writeJson(
                `${paymentsUrl(building)}/${payment.id}/status`,
                { ...values, status: 'reversed' },
            )) as { data: Payment };
            reversed(answer.data);
        },
    };
}

export function refundForm(
    t: ReturnType<typeof useLocale>['t'],
    building: string,
    payment: Payment,
    left: string,
): RecordCreateDefinition {
    return {
        label: t('refund.ask'),
        description: t('refund.ask_hint'),
        fields: [
            {
                name: 'amount',
                label: t('credit.amount'),
                hint: t('refund.left').replace('{amount}', left),
                type: 'number',
                min: 0.01,
                step: 0.01,
                defaultValue: payment.unallocated,
            },
            { name: 'reason', label: t('meters.reason'), long: 500 },
        ],
        save: async (values) => {
            await writeJson(
                `${paymentsUrl(building)}/${payment.id}/refunds`,
                values,
                'POST',
            );
        },
    };
}

export function rejectRefundForm(
    t: ReturnType<typeof useLocale>['t'],
    building: string,
    refund: Refund,
): RecordCreateDefinition {
    return {
        label: t('refund.reject'),
        description: `${refund.refund_no}. ${t('refund.reject_hint')}`,
        fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
        save: async (values) => {
            await writeJson(`${refundsUrl(building)}/${refund.id}/status`, {
                ...values,
                status: 'rejected',
            });
        },
    };
}

// How an approved refund was given to the customer.
export function giveRefundForm(
    t: ReturnType<typeof useLocale>['t'],
    building: string,
    refund: Refund,
    today: string,
    methods: readonly { value: string; label: string }[],
): RecordCreateDefinition {
    return {
        label: t('refund.give'),
        description: `${refund.refund_no}. ${t('refund.give_hint')}`,
        fields: [
            {
                name: 'given_on',
                label: t('refund.day'),
                type: 'date',
                defaultValue: today,
            },
            {
                name: 'method',
                label: t('payment.method'),
                defaultValue: 'cash',
                options: methods,
            },
            {
                name: 'reference',
                label: t('payment.reference'),
                hint: t('payment.reference_hint'),
                optional: true,
            },
        ],
        save: async (values) => {
            await writeJson(`${refundsUrl(building)}/${refund.id}/status`, {
                ...values,
                status: 'completed',
            });
        },
    };
}
