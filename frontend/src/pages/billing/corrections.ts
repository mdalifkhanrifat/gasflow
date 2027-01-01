import { writeJson } from '@/api/client';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { useLocale } from '@/composables/useLocale';
import { buildingsUrl } from '../buildings/buildings';
import { type CreditNote, type Dispute, invoicesUrl } from './billing';

// The forms that correct an issued bill (Phase 8C). The manager writes
// credit notes and disputes, an administrator decides the credit notes.
type T = ReturnType<typeof useLocale>['t'];

export const disputeCategories = [
    'reading',
    'rate',
    'charge',
    'customer',
    'other',
] as const;

export const creditNotesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/credit-notes`;
export const disputesUrl = (building: string): string =>
    `${buildingsUrl}/${building}/billing-disputes`;

export function creditForm(
    t: T,
    building: string,
    invoice: string,
    most: string,
): RecordCreateDefinition {
    return {
        label: t('credit.add'),
        description: t('credit.add_hint'),
        fields: [
            {
                name: 'amount',
                label: t('credit.amount'),
                hint: t('credit.most').replace('{amount}', most),
                type: 'number',
                min: 0.01,
                step: 0.01,
            },
            { name: 'reason', label: t('meters.reason'), long: 500 },
        ],
        save: async (values) => {
            await writeJson(
                `${invoicesUrl(building)}/${invoice}/credit-notes`,
                values,
                'POST',
            );
        },
    };
}

export function takeCreditBackForm(
    t: T,
    building: string,
    note: CreditNote,
    status: 'rejected' | 'void',
): RecordCreateDefinition {
    return {
        label: t(`credit.step.${status}`),
        description: `${note.credit_note_no}. ${t(`credit.confirm.${status}`)}`,
        fields: [{ name: 'reason', label: t('meters.reason'), long: 500 }],
        save: async (values) => {
            await writeJson(`${creditNotesUrl(building)}/${note.id}/status`, {
                ...values,
                status,
            });
        },
    };
}

export function disputeForm(
    t: T,
    building: string,
    invoice: string,
): RecordCreateDefinition {
    return {
        label: t('dispute.add'),
        description: t('dispute.add_hint'),
        fields: [
            {
                name: 'category',
                label: t('dispute.category'),
                defaultValue: 'reading',
                options: disputeCategories.map((value) => ({
                    value,
                    label: t(`dispute.category.${value}`),
                })),
            },
            {
                name: 'description',
                label: t('dispute.description'),
                long: 2000,
            },
        ],
        save: async (values) => {
            await writeJson(
                `${invoicesUrl(building)}/${invoice}/disputes`,
                values,
                'POST',
            );
        },
    };
}

export function answerForm(
    t: T,
    building: string,
    dispute: Dispute,
    status: 'resolved' | 'rejected' | 'closed',
): RecordCreateDefinition {
    return {
        label: t(`dispute.step.${status}`),
        description: `${dispute.dispute_no}. ${t(`dispute.confirm.${status}`)}`,
        fields: [
            {
                name: 'resolution',
                label: t('dispute.resolution'),
                long: 2000,
            },
        ],
        save: async (values) => {
            await writeJson(`${disputesUrl(building)}/${dispute.id}/status`, {
                ...values,
                status,
            });
        },
    };
}
