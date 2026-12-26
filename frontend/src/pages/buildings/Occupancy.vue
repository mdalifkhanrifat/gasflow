<script setup lang="ts">
import { ArrowLeft, CircleCheck } from '@lucide/vue';
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { RouterLink } from 'vue-router';
import { readJson, writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import {
    type TableColumn,
    useWholeListSource,
} from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { formatDate, formatNumber } from '@/lib/format';
import {
    type Building,
    buildingsUrl,
    type Occupancy,
    occupancyTypes,
    type Vacancy,
} from './buildings';

// Who lives in one flat over time (D80-6E), opened from the Flats page, with
// the days it stood empty. occupancy.view reads it; meta.manages allows
// placing a customer of the organization and ending or cancelling a stay.
const props = defineProps<{ building: string; flat: string }>();
const { t, locale } = useLocale();
const { statusOptions } = useStatusCatalogue();
const changes = useTemplateRef('changes');
const buildingName = ref('');
const flatCode = ref('');
const manages = ref(false);
const vacancies = ref<Vacancy[]>([]);
const url = `${buildingsUrl}/${props.building}/flats/${props.flat}/occupancies`;

watchEffect(() => {
    document.title =
        [t('occupancy.title'), flatCode.value, buildingName.value]
            .filter(Boolean)
            .join(' - ') + ' - GasFlow';
});

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}`,
        )) as { data: Building };
        buildingName.value = answer.data.name;
    } catch {
        // The list says that the flat cannot be opened.
    }
}
void loadBuilding();

const customerName = (row: Occupancy): string =>
    row.customer
        ? `${row.customer.name} (${row.customer.code})`
        : t('occupancy.other_customer');

const columns = computed<TableColumn<Occupancy>[]>(() => [
    {
        key: 'customer',
        label: t('occupancy.customer'),
        value: customerName,
        sortable: true,
    },
    {
        key: 'occupancy_type',
        label: t('occupancy.type'),
        value: (row) => t(`occupancy.type.${row.occupancy_type}`),
        sortable: true,
    },
    {
        key: 'is_primary_contact',
        label: t('occupancy.primary'),
        value: (row) => (row.is_primary_contact ? t('occupancy.yes') : ''),
    },
    {
        key: 'valid_from',
        label: t('ownership.valid_from'),
        value: (row) => row.valid_from,
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'valid_to',
        label: t('ownership.valid_to'),
        value: (row) => row.valid_to ?? '',
        type: 'date',
        includeYear: true,
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'flat_occupancies',
        sortable: true,
    },
]);

const source = useWholeListSource<Occupancy>(
    url,
    () => columns.value,
    (meta) => {
        manages.value = meta.manages === true;
        vacancies.value = (meta.vacancies as Vacancy[] | undefined) ?? [];
        flatCode.value =
            (meta.flat as { code: string } | undefined)?.code ?? '';
    },
);

const vacancyText = (vacancy: Vacancy): string =>
    vacancy.to
        ? `${formatDate(vacancy.from, locale.value, true)} – ${formatDate(vacancy.to, locale.value, true)}`
        : t('occupancy.empty_since').replace(
              '{day}',
              formatDate(vacancy.from, locale.value, true),
          );

// The customers to place, as the user searches them.
async function findCustomers(
    text: string,
): Promise<{ value: string; label: string }[]> {
    const query = new URLSearchParams({ per_page: '25' });
    if (text) {
        query.set('search', text);
    }
    const payload = (await readJson(`/api/v1/customers?${query}`)) as {
        data: { id: string; customer_code: string; full_name: string }[];
    };
    return payload.data.map((customer) => ({
        value: customer.id,
        label: `${customer.full_name} (${customer.customer_code})`,
    }));
}

const today = (): string => new Date().toLocaleDateString('sv');

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    manages.value
        ? {
              label: t('occupancy.place'),
              description: [flatCode.value, buildingName.value]
                  .filter(Boolean)
                  .join(' - '),
              layout: 'sheet',
              fields: [
                  {
                      name: 'customer',
                      label: t('occupancy.customer'),
                      search: findCustomers,
                  },
                  {
                      name: 'occupancy_type',
                      label: t('occupancy.type'),
                      defaultValue: 'tenant',
                      options: occupancyTypes.map((type) => ({
                          value: type,
                          label: t(`occupancy.type.${type}`),
                      })),
                  },
                  {
                      name: 'valid_from',
                      label: t('ownership.valid_from'),
                      type: 'date',
                      defaultValue: today(),
                  },
                  {
                      name: 'valid_to',
                      label: t('ownership.valid_to'),
                      hint: t('occupancy.until_hint'),
                      type: 'date',
                      optional: true,
                  },
                  {
                      name: 'is_primary_contact',
                      label: t('occupancy.primary'),
                      hint: t('occupancy.primary_hint'),
                      defaultValue: '0',
                      options: [
                          { value: '0', label: t('occupancy.no') },
                          { value: '1', label: t('occupancy.yes') },
                      ],
                  },
              ],
              save: async (values) => {
                  await writeJson(url, values, 'POST');
                  await source.refresh();
              },
          }
        : undefined,
);

function close(row: Occupancy): void {
    const meter = row.meter;
    const faulty = meter?.status === 'faulty';
    changes.value?.edit({
        url: `${url}/${row.id}/status`,
        label: t('module.change_status'),
        record: customerName(row),
        fields: [
            {
                name: 'status',
                label: t('module.new_status'),
                defaultValue: 'ended',
                options: statusOptions('flat_occupancies')
                    // While a meter is billed to it, its handover is cancelled first.
                    .filter(
                        ({ code }) =>
                            code !== 'active' &&
                            !(meter && code === 'cancelled'),
                    )
                    .map(({ code, label }) => ({ value: code, label })),
            },
            {
                name: 'valid_to',
                label: t('ownership.valid_to'),
                hint: t('occupancy.close_hint'),
                type: 'date',
                min: row.valid_from,
                defaultValue: row.valid_to ?? today(),
                optional: true,
            },
            ...(meter
                ? [
                      {
                          name: 'closing_reading',
                          label: t('meters.closing_reading'),
                          hint: t(
                              faulty
                                  ? 'meters.closing_faulty_hint'
                                  : 'occupancy.meter_hint',
                          )
                              .replace('{meter}', meter.meter_number)
                              .replace(
                                  '{reading}',
                                  formatNumber(
                                      Number(meter.opening_reading),
                                      locale.value,
                                  ),
                              ),
                          type: 'number' as const,
                          min: 0,
                          step: 0.000001,
                          optional: faulty,
                      },
                      {
                          name: 'reason',
                          label: t('meters.reason'),
                          optional: true,
                      },
                  ]
                : []),
        ],
    });
}
</script>

<template>
    <ModuleListing
        export-filename="occupancy.csv"
        :title="t('occupancy.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => String(row.id)"
        :create-record="createRecord"
    >
        <template #intro>
            <div class="flex flex-wrap items-center gap-3">
                <RouterLink
                    :to="{ name: 'building-flats', params: { building } }"
                    class="ui-button"
                >
                    <ArrowLeft />
                    {{ t('flats.title') }}
                </RouterLink>
                <p class="text-sm text-ink-muted">
                    {{ [flatCode, buildingName].filter(Boolean).join(' - ') }}
                </p>
            </div>
            <section
                v-if="vacancies.length"
                class="grid gap-1 text-sm"
                aria-labelledby="occupancy-vacancies"
            >
                <h2 id="occupancy-vacancies" class="font-medium text-ink">
                    {{ t('occupancy.vacancies') }}
                </h2>
                <ul class="flex flex-wrap gap-x-4 gap-y-1 text-ink-muted">
                    <li v-for="vacancy in vacancies" :key="vacancy.from">
                        {{ vacancyText(vacancy) }}
                    </li>
                </ul>
            </section>
        </template>
        <template #row-actions="{ row }">
            <button
                v-if="manages && row.status === 'active'"
                type="button"
                class="table-action"
                :title="t('module.change_status')"
                :aria-label="
                    t('module.change_status') + ': ' + customerName(row)
                "
                @click="close(row)"
            >
                <CircleCheck />
            </button>
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="source.refresh()" />
</template>
