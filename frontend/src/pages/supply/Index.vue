<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { serverTableSource, type TableSource } from '@/lib/tableQuery';
import { type Building, buildingsUrl } from '../buildings/buildings';
import ReceiptSheet from './ReceiptSheet.vue';
import { type SupplyReceipt, supplyUrl } from './supply';
import { cancelForm, receiptForm } from './supplyForms';

// The gas the organization bought for a building (D80-7G). gas_supply.view
// there reads it; meta.manages allows writing receipts, meta.shows_costs
// seeing what was paid. The server checks each again.
const props = defineProps<{ building: string }>();
const language = useLocale();
const { t } = language;
const { notify } = useToast();
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const workDialog = useTemplateRef('workDialog');
const working = ref<RecordCreateDefinition>();
const record = ref<Building>();
const manages = ref(false);
const showsCosts = ref(false);
const url = supplyUrl(props.building);
const timezone = computed(() => record.value?.timezone ?? 'Asia/Dhaka');

watchEffect(() => {
    document.title =
        [t('supply.title'), record.value?.name].filter(Boolean).join(' - ') +
        ' - GasFlow';
});

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}`,
        )) as { data: Building };
        record.value = answer.data;
    } catch {
        // The list below says that the building cannot be opened.
    }
}
void loadBuilding();

const source: TableSource<SupplyReceipt> = serverTableSource(
    url,
    (item) => item as SupplyReceipt,
    (meta) => {
        manages.value = meta.manages === true;
        showsCosts.value = meta.shows_costs === true;
    },
);

const columns = computed<TableColumn<SupplyReceipt>[]>(() => [
    {
        key: 'supply_no',
        label: t('supply.number'),
        value: (row) => row.supply_no,
        sortable: true,
    },
    {
        key: 'supply_date',
        label: t('supply.date'),
        value: (row) => row.supply_date,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'supplier_name',
        label: t('supply.supplier'),
        value: (row) => row.supplier_name,
    },
    {
        key: 'quantity',
        label: t('supply.quantity'),
        value: (row) => row.quantity,
        type: 'number',
        sortable: true,
    },
    ...(showsCosts.value
        ? [
              {
                  key: 'total_cost',
                  label: t('supply.total_cost'),
                  value: (row: SupplyReceipt) => row.total_cost ?? '',
                  type: 'money' as const,
              },
          ]
        : []),
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'gas_supply_receipts',
        sortable: true,
    },
]);

const createRecord = computed(() =>
    manages.value ? receiptForm(language, url, timezone.value) : undefined,
);

async function openWork(
    work: 'edit' | 'cancel',
    receipt: SupplyReceipt,
): Promise<void> {
    working.value =
        work === 'edit'
            ? receiptForm(language, url, timezone.value, receipt)
            : cancelForm(language, url, receipt);
    await nextTick();
    await workDialog.value?.open();
}

function worked(): void {
    notify(t('module.saved'));
    listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="gas-supply.csv"
        :title="t('supply.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
        :view-record="(row) => sheet?.open(row)"
    >
        <template #intro>
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink :to="{ name: 'buildings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('buildings.title') }}
                </RouterLink>
                <p v-if="record" class="text-sm text-ink-muted">
                    {{ record.name }} ({{ record.code }})
                </p>
            </div>
            <p class="text-sm text-ink-muted">{{ t('supply.intro') }}</p>
        </template>
    </ModuleListing>
    <ReceiptSheet
        ref="sheet"
        :url="url"
        :manages="manages"
        @work="openWork"
        @changed="listing?.reload()"
    />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="supply-work-title"
        :definition="working"
        @created="worked"
    />
</template>
