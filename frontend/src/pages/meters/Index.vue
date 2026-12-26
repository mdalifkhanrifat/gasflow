<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed, nextTick, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson, writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import RecordCreateDialog, {
    type RecordCreateDefinition,
} from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { useToast } from '@/composables/useToast';
import { serverTableSource } from '@/lib/tableQuery';
import { type Building, buildingsUrl } from '../buildings/buildings';
import { type MeterType, meterTypesUrl } from '../meter-types/meterTypes';
import {
    billableOccupants,
    cancelHandoverForm,
    handoverForm,
    handoverPlacement,
} from './handoverForms';
import { meterFields, workForm } from './meterForms';
import {
    hasEnded,
    type Meter,
    type MeterHandover,
    type MeterHistory,
    type MeterWork,
    metersUrl,
    movableMeterStatuses,
} from './meters';
import MeterSheet from './MeterSheet.vue';

// The meters of one building (D80-7C). meter.view there reads them;
// meta.manages allows adding, changing and deleting them here, and placing,
// replacing and removing them from the sheet of a meter.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const { nextStatuses } = useStatusCatalogue();
const { notify } = useToast();
const listing = useTemplateRef('listing');
const changes = useTemplateRef('changes');
const sheet = useTemplateRef('sheet');
const workDialog = useTemplateRef('workDialog');
const working = ref<RecordCreateDefinition>();
const record = ref<Building>();
const manages = ref(false);
const types = ref<MeterType[]>([]);
const url = metersUrl(props.building);
const timezone = computed(() => record.value?.timezone ?? 'Asia/Dhaka');

watchEffect(() => {
    document.title =
        [t('meters.title'), record.value?.name].filter(Boolean).join(' - ') +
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

async function loadTypes(): Promise<void> {
    try {
        const answer = (await readJson(meterTypesUrl)) as { data: MeterType[] };
        types.value = answer.data;
    } catch {
        // The list then shows the codes, and no meter can be added.
    }
}
void loadTypes();

// A switched-off type is not sent to everyone; its code stands in for it.
function typeName(code: string): string {
    const type = types.value.find((item) => item.code === code);
    return type?.name[locale.value] ?? type?.name.en ?? code;
}

function placeOf(row: Meter): string {
    if (!row.placement) {
        return hasEnded(row) ? '' : t('meters.not_placed');
    }
    return row.placement.flat?.code ?? t('meters.building_itself');
}

const source = serverTableSource(
    url,
    (item) => item as Meter,
    (meta) => {
        manages.value = meta.manages === true;
    },
);

const columns = computed<TableColumn<Meter>[]>(() => [
    {
        key: 'meter_number',
        label: t('meters.number'),
        value: (row) => row.meter_number,
        sortable: true,
    },
    {
        key: 'meter_type',
        label: t('meters.type'),
        value: (row) => typeName(row.meter_type),
        sortable: true,
    },
    {
        key: 'flat',
        label: t('meters.place'),
        value: placeOf,
        sortable: true,
    },
    {
        key: 'installed_at',
        label: t('meters.installed_at'),
        value: (row) => row.installed_at ?? '',
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'meters',
        sortable: true,
    },
]);

const createRecord = computed<RecordCreateDefinition | undefined>(() => {
    const choices = types.value.filter((type) => type.status === 'active');
    return manages.value && choices.length
        ? {
              label: t('meters.add'),
              description: record.value?.name,
              layout: 'sheet',
              fields: [
                  {
                      name: 'meter_type',
                      label: t('meters.type'),
                      hint: t('meters.type_hint'),
                      defaultValue: choices.some(
                          ({ code }) => code === 'sub_meter',
                      )
                          ? 'sub_meter'
                          : choices[0]?.code,
                      options: choices.map(({ code }) => ({
                          value: code,
                          label: typeName(code),
                      })),
                  },
                  ...meterFields(t),
              ],
              save: async (values) => {
                  await writeJson(url, values, 'POST');
              },
          }
        : undefined;
});

const statusesFor = (row: Meter): string[] =>
    nextStatuses('meters', row.status)
        .map(({ code }) => code)
        .filter((code) => movableMeterStatuses.includes(code));

async function startWork(
    work: MeterWork,
    meter: Meter,
    history: MeterHistory,
): Promise<void> {
    await openWork(
        workForm(t, work, props.building, timezone.value, meter, history),
    );
}

async function openWork(definition: RecordCreateDefinition): Promise<void> {
    working.value = definition;
    await nextTick();
    await workDialog.value?.open();
}

async function startHandover(
    meter: Meter,
    history: MeterHistory,
    handovers: readonly MeterHandover[],
): Promise<void> {
    const placement = handoverPlacement(history);
    if (!placement) {
        return;
    }
    try {
        const occupants = await billableOccupants(
            props.building,
            placement,
            handovers,
        );
        if (!occupants.length) {
            notify(t('meters.no_occupant'), 'danger');
            return;
        }
        await openWork(
            handoverForm(
                t,
                props.building,
                timezone.value,
                meter,
                placement,
                handovers,
                occupants,
            ),
        );
    } catch {
        notify(t('module.load_failed'), 'danger');
    }
}

function worked(): void {
    notify(t('module.saved'));
    listing.value?.reload();
}
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="meters.csv"
        :title="t('meters.title')"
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
            <p class="text-sm text-ink-muted">{{ t('meters.intro') }}</p>
        </template>
        <template #row-actions="{ row }">
            <RecordChangeButtons
                v-if="manages"
                :record="row.meter_number"
                :only="
                    statusesFor(row).length
                        ? ['edit', 'status', 'remove']
                        : ['edit', 'remove']
                "
                @edit="
                    changes?.edit({
                        url: `${url}/${row.id}`,
                        label: t('meters.edit'),
                        record: row.meter_number,
                        fields: meterFields(t, row),
                    })
                "
                @status="
                    changes?.changeStatus({
                        url: `${url}/${row.id}`,
                        record: row.meter_number,
                        entity: 'meters',
                        current: row.status,
                        codes: statusesFor(row),
                        hint: t('meters.status_hint'),
                    })
                "
                @remove="
                    changes?.remove({
                        url: `${url}/${row.id}`,
                        title: t('meters.delete_title'),
                        message: t('meters.delete_message').replace(
                            '{meter}',
                            row.meter_number,
                        ),
                        done: t('meters.deleted'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <MeterSheet
        ref="sheet"
        :url="url"
        :timezone="timezone"
        :manages="manages"
        :type-name="typeName"
        @work="startWork"
        @handover="startHandover"
        @cancel-handover="
            (meter, handover) =>
                openWork(cancelHandoverForm(t, building, meter, handover))
        "
    />
    <RecordCreateDialog
        v-if="working"
        ref="workDialog"
        title-id="meter-work-title"
        :definition="working"
        @created="worked"
    />
    <RecordChanges ref="changes" @changed="listing?.reload()" />
</template>
