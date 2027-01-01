<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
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
import AgreementSheet from './AgreementSheet.vue';
import {
    type Agreement,
    agreementForm,
    agreementsUrl,
    moveForm,
    waiveForm,
} from './installations';

// The installation agreements of a building, newest first (billing.view,
// Phase 8E). The gas vendor drafts them (meta.manages), its admin starts,
// stops and cancels them and waives a part (meta.decides).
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

const source = serverTableSource(
    agreementsUrl(props.building),
    (item) => item as Agreement,
    (meta) => {
        manages.value = meta.manages === true;
        decides.value = meta.decides === true;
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
        label: t('installation.amount'),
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
        @changed="listing?.reload()"
        @edit="(item) => work(item, agreementForm(t, building, today(), item))"
        @move="
            (item, status) => work(item, moveForm(t, building, item, status))
        "
        @waive="(item, part) => work(item, waiveForm(t, building, item, part))"
    />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="installation-work-title"
        :definition="working"
        @created="saved"
    />
</template>
