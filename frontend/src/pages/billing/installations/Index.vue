<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { useRouter } from 'vue-router';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import BillingIntro from '../BillingIntro.vue';
import { usePaymentForm } from '../payments/payments';
import AgreementSheet from './AgreementSheet.vue';
import {
    type Agreement,
    agreementForm,
    agreementsUrl,
    moveForm,
    owedDirectly,
    waiveForm,
} from './installations';

// The installation agreements of a building, newest first (billing.view,
// Phase 8E). The gas vendor drafts them (meta.manages), its admin starts,
// stops and cancels them and waives a part (meta.decides). Parts that no
// bill takes are paid here (meta.receives, Phase 9D).
const props = defineProps<{ building: string }>();
const { t } = useLocale();
const { notify } = useToast();
const title = computed(() => t('navigation.installations'));
const { record, today } = usePricedBuilding(props.building, title);
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const workDialog = useTemplateRef('workDialog');
const working = ref<RecordCreateDefinition>();
// The agreement the form is about, shown again once it is saved.
let worked: Agreement | undefined;
const manages = ref(false);
const decides = ref(false);
const receives = ref(false);

const source = serverTableSource(
    agreementsUrl(props.building),
    (item) => item as Agreement,
    (meta) => {
        manages.value = meta.manages === true;
        decides.value = meta.decides === true;
        receives.value = meta.receives === true;
    },
);

const columns = computed<TableColumn<Agreement>[]>(() => [
    {
        key: 'agreement_no',
        label: t('installation.number'),
        value: (row) => row.agreement_no,
    },
    {
        key: 'flat',
        label: t('module.flat'),
        value: (row) => row.flat.code ?? '',
    },
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.customer,
    },
    {
        key: 'vendor',
        label: t('ownership.vendor'),
        value: (row) => row.vendor ?? '',
    },
    {
        key: 'principal_amount',
        label: t('dashboard.amount'),
        value: (row) => Number(row.principal_amount),
        type: 'money',
        sortable: true,
    },
    {
        key: 'billed_amount',
        label: t('installation.billed'),
        value: (row) => Number(row.billed_amount),
        type: 'money',
    },
    {
        key: 'start_date',
        label: t('installation.start'),
        value: (row) => row.start_date,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'installation_agreements',
        sortable: true,
    },
]);

const createRecord = computed(() =>
    manages.value ? agreementForm(t, props.building, today()) : undefined,
);

async function work(
    agreement: Agreement,
    form: RecordCreateDefinition,
): Promise<void> {
    worked = agreement;
    working.value = form;
    await nextTick();
    await workDialog.value?.open();
}

const router = useRouter();
const payDialog = useTemplateRef('payDialog');
const paying = ref<Agreement>();
const { form: payForm, reset } = usePaymentForm({
    building: props.building,
    today,
    agreement: () =>
        paying.value && {
            id: paying.value.id,
            customer: paying.value.customer,
            owed: owedDirectly(paying.value),
        },
    received: (payment) =>
        void router.push({
            name: 'building-payment',
            params: { building: props.building, payment: payment.id },
        }),
});
async function pay(agreement: Agreement): Promise<void> {
    paying.value = agreement;
    reset();
    await nextTick();
    await payDialog.value?.open();
}

function saved(): void {
    notify(t('module.saved'));
    listing.value?.reload();
    if (worked) {
        sheet.value?.open(worked);
    }
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="installation-agreements.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
        :view-record="(row) => sheet?.open(row)"
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="installments"
            />
            <p class="text-sm text-ink-muted">{{ t('installation.intro') }}</p>
        </template>
    </ModuleListing>
    <AgreementSheet
        ref="sheet"
        :building="building"
        :manages="manages"
        :decides="decides"
        :receives="receives"
        @pay="pay"
        @changed="listing?.reload()"
        @edit="(item) => work(item, agreementForm(t, building, today(), item))"
        @move="
            (item, status) => work(item, moveForm(t, building, item, status))
        "
        @waive="(item, part) => work(item, waiveForm(t, building, item, part))"
    />
    <RecordCreateDialog
        v-if="paying"
        ref="payDialog"
        title-id="installation-payment-title"
        :definition="payForm"
        @created="notify(t('module.saved'))"
    />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="installation-work-title"
        :definition="working"
        @created="saved"
    />
</template>
