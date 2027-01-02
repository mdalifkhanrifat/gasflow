<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { readJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { serverTableSource } from '@/lib/tableQuery';
import { hasEnded, type Meter, metersUrl } from '../meters/meters';
import { usePricedBuilding } from '../tariffs/tariffs';
import {
    cancelChangeForm,
    changeForm,
    changesUrl,
    type SupplyChange,
} from './changes';
import ChangeSheet from './ChangeSheet.vue';

// When a building got other gas (gas_supply.view, Phase 8D), newest first.
// Its own organization records it (meta.manages), with another vendor too
// (meta.changes_vendor), and its admin verifies or cancels it (meta.decides).
const props = defineProps<{ building: string }>();
const language = useLocale();
const { t } = language;
const { notify } = useToast();
const title = computed(() => t('navigation.supply_changes'));
const { record, today } = usePricedBuilding(props.building, title);
const listing = useTemplateRef('listing');
const sheet = useTemplateRef('sheet');
const cancelDialog = useTemplateRef('cancelDialog');
const cancelling = ref<RecordCreateDefinition>();
const manages = ref(false);
const decides = ref(false);
const changesVendor = ref(false);
// The building's main meters, once read for someone who records.
const meters = ref<Meter[]>();
const vendors = ref<{ public_id: string; name: string }[]>([]);
const suppliers = ref<string[]>([]);
const unread = ref(false);
const url = changesUrl(props.building);

const source = serverTableSource(
    url,
    (item) => item as SupplyChange,
    (meta) => {
        manages.value = meta.manages === true;
        decides.value = meta.decides === true;
        suppliers.value = Array.isArray(meta.suppliers)
            ? meta.suppliers.map(String)
            : [];
        changesVendor.value = meta.changes_vendor === true;
    },
);

// What the form needs, read only for someone who records.
watch(manages, async (value) => {
    if (!value || meters.value) {
        return;
    }
    try {
        const [main, directory] = (await Promise.all([
            readJson(
                `${metersUrl(props.building)}?filter[meter_type]=main&per_page=100`,
            ),
            changesVendor.value
                ? readJson('/api/v1/gas-vendors')
                : { data: [] },
        ])) as [{ data: Meter[] }, { data: typeof vendors.value }];
        vendors.value = directory.data;
        meters.value = main.data.filter((meter) => !hasEnded(meter));
    } catch {
        unread.value = true;
    }
});

const columns = computed<TableColumn<SupplyChange>[]>(() => [
    {
        key: 'effective_on',
        label: t('supply_change.day'),
        value: (row) => row.effective_on,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'reason',
        label: t('meters.reason'),
        value: (row) => t(`supply_change.reason.${row.reason}`),
    },
    {
        key: 'supplier_name',
        label: t('supply_change.supplier'),
        value: (row) => row.supplier_name ?? '',
    },
    {
        key: 'vendor',
        label: t('ownership.vendor'),
        value: (row) => row.vendor.name ?? '',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'supply_changes',
        sortable: true,
    },
]);

const createRecord = computed(() =>
    manages.value && meters.value?.length
        ? changeForm(
              language,
              url,
              today(),
              meters.value,
              vendors.value,
              suppliers.value,
          )
        : undefined,
);

async function openCancel(change: SupplyChange): Promise<void> {
    cancelling.value = cancelChangeForm(language, url, change);
    await nextTick();
    await cancelDialog.value?.open();
}

function cancelled(): void {
    notify(t('module.saved'));
    listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="gas-changes.csv"
        :title="title"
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
            <p class="text-sm text-ink-muted">{{ t('supply_change.intro') }}</p>
            <p v-if="unread" role="alert" class="text-sm text-danger">
                {{ t('supply_change.unread') }}
            </p>
            <p v-else-if="manages && meters?.length === 0" class="text-sm">
                {{ t('supply_change.no_main_meter') }}
                <RouterLink
                    :to="{ name: 'building-meters', params: { building } }"
                    class="underline"
                    >{{ t('meters.title') }}</RouterLink
                >
            </p>
        </template>
    </ModuleListing>
    <ChangeSheet
        ref="sheet"
        :url="url"
        :decides="decides"
        @cancel="openCancel"
        @changed="listing?.reload()"
    />
    <RecordCreateDialog
        v-if="cancelling"
        ref="cancelDialog"
        title-id="supply-change-cancel-title"
        :definition="cancelling"
        @created="cancelled"
    />
</template>
