import { readJson, writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { buildingsUrl, type Flat } from '../../buildings/buildings';
import { plainNumber } from '../../meters/meters';

// What a customer pays a gas vendor for the installation in a flat, in equal
// monthly parts on the bills (…/installation-agreements, Phase 8E). The parts
// come with one agreement alone, and exist once it has started.
type T = ReturnType<typeof useLocale>['t'];
type Person = { id: string; name: string } | null;

export interface Installment {
    id: number;
    no: number;
    due_on: string;
    amount: string;
    paid: string;
    status: string;
    // No bill takes it: who left, or a customer of an earlier vendor, pays it.
    owed_directly: boolean;
    // The bill it is on, unless that is void.
    invoice: { id: string; invoice_no: string; status: string } | null;
}

export interface Agreement {
    id: number;
    agreement_no: string;
    description: string;
    vendor: string | null;
    flat: { id: number; code: string | null };
    customer: string;
    principal_amount: string;
    installment_count: number;
    start_date: string;
    status: string;
    billed_amount: string;
    scheduled_amount: string;
    waived_amount: string;
    // Paid without a bill.
    direct_amount: string;
    installments?: Installment[];
    created_by: Person;
    approved_by: Person;
}

// The moves that ask for a reason; starting a draft asks for none.
export type ReasonedMove = 'defaulted' | 'active' | 'cancelled';

// What is left to pay of it without a bill.
export const owedDirectly = (agreement: Agreement): number =>
    (agreement.installments ?? [])
        .filter((part) => part.owed_directly)
        .reduce(
            (sum, part) => sum + Number(part.amount) - Number(part.paid),
            0,
        );

export const agreementsUrl = (building: string): string =>
    `${buildingsUrl}/${building}/installation-agreements`;

// As installation_schedule() shares the amount: the last part has the rest.
export function partsOf(
    principal: string,
    count: number,
): { each: number; last: number } {
    const cents = Math.round(Number(principal) * 100);
    const each = Math.floor(cents / count);
    return { each: each / 100, last: (cents - each * (count - 1)) / 100 };
}

// New, or a changed draft. The server takes the customer from the flat.
export function agreementForm(
    t: T,
    building: string,
    today: string,
    draft?: Agreement,
): RecordCreateDefinition {
    const url = agreementsUrl(building);
    return {
        label: t(draft ? 'installation.edit' : 'installation.add'),
        description: t('installation.form_hint'),
        layout: 'sheet',
        fields: [
            {
                name: 'flat_id',
                label: t('module.flat'),
                hint: t('installation.flat_hint'),
                defaultValue: draft && String(draft.flat.id),
                search: async (text) => {
                    const query = new URLSearchParams({ per_page: '25' });
                    if (text) {
                        query.set('search', text);
                    }
                    const { data } = (await readJson(
                        `${buildingsUrl}/${building}/flats?${query}`,
                    )) as { data: Flat[] };
                    const found = data.map(({ id, code }) => ({
                        value: String(id),
                        label: code,
                    }));
                    // The draft's own flat, when it is not among the first.
                    return draft &&
                        !text &&
                        !found.some(
                            ({ value }) => value === String(draft.flat.id),
                        )
                        ? [
                              {
                                  value: String(draft.flat.id),
                                  label: draft.flat.code ?? '',
                              },
                              ...found,
                          ]
                        : found;
                },
            },
            {
                name: 'agreement_no',
                label: t('installation.number'),
                defaultValue: draft?.agreement_no,
            },
            {
                name: 'description',
                label: t('installation.description'),
                hint: t('installation.description_hint'),
                defaultValue: draft?.description,
                long: 200,
            },
            {
                name: 'principal_amount',
                label: t('installation.amount'),
                hint: t('installation.amount_hint'),
                type: 'number',
                min: 0.01,
                step: 0.01,
                defaultValue: plainNumber(draft?.principal_amount ?? null),
            },
            {
                name: 'installment_count',
                label: t('installation.count'),
                hint: t('installation.count_hint'),
                type: 'number',
                min: 1,
                step: 1,
                defaultValue: String(draft?.installment_count ?? 12),
            },
            {
                name: 'start_date',
                label: t('installation.start'),
                hint: t('installation.start_hint'),
                type: 'date',
                defaultValue: draft?.start_date ?? today,
            },
        ],
        save: async (values) => {
            await writeJson(
                draft ? `${url}/${draft.id}` : url,
                values,
                draft ? 'PUT' : 'POST',
            );
        },
    };
}

const reasonForm = (
    t: T,
    key: 'resume' | 'defaulted' | 'cancelled' | 'waive',
    about: string,
    url: string,
    status: string,
): RecordCreateDefinition => ({
    label: t(`installation.work.${key}`),
    description: `${about}. ${t(`installation.confirm.${key}`)}`,
    fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
    save: async (values) => {
        await writeJson(url, { ...values, status });
    },
});

export const moveForm = (
    t: T,
    building: string,
    agreement: Agreement,
    status: ReasonedMove,
): RecordCreateDefinition =>
    reasonForm(
        t,
        status === 'active' ? 'resume' : status,
        agreement.agreement_no,
        `${agreementsUrl(building)}/${agreement.id}/status`,
        status,
    );

export const waiveForm = (
    t: T,
    building: string,
    agreement: Agreement,
    part: Installment,
): RecordCreateDefinition =>
    reasonForm(
        t,
        'waive',
        `${agreement.agreement_no}, ${part.no}/${agreement.installment_count}`,
        `${agreementsUrl(building)}/${agreement.id}/installments/${part.id}/status`,
        'waived',
    );
