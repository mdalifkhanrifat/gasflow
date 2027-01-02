<script setup lang="ts">
import { computed, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import RecordChangeButtons from '@/components/app/modules/RecordChangeButtons.vue';
import RecordChanges from '@/components/app/modules/RecordChanges.vue';
import type { RecordCreateDefinition } from '@/components/app/modules/RecordCreateDialog.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useCan } from '@/composables/useCan';
import { type Locale, locales, useLocale } from '@/composables/useLocale';
import { serverTableSource } from '@/lib/tableQuery';
import { type Customer, customersUrl } from './customers';

// The organization's customers (D80-6C): read with customer.view, added,
// changed and deleted with customer.manage.
const { t } = useLocale();
const { can } = useCan();
const listing = useTemplateRef('listing');
const changes = useTemplateRef('changes');

watchEffect(() => {
    document.title = t('customers.title') + ' - GasFlow';
});

const source = serverTableSource(customersUrl, (item) => item as Customer);

const columns = computed<TableColumn<Customer>[]>(() => [
    {
        key: 'full_name',
        label: t('customers.name'),
        value: (row) => row.full_name,
        sortable: true,
    },
    {
        key: 'customer_code',
        label: t('customers.code'),
        value: (row) => row.customer_code,
        sortable: true,
    },
    {
        key: 'phone',
        label: t('customers.phone'),
        value: (row) => row.phone ?? '',
    },
    {
        key: 'email',
        label: t('customers.email'),
        value: (row) => row.email ?? '',
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'customers',
        sortable: true,
    },
]);

// What the record dialog shows besides the columns.
function moreDetails(row: Customer): { label: string; value: string }[] {
    return [
        { label: t('customers.address'), value: row.address },
        {
            label: t('customers.language'),
            value: t(`organizations.locale.${row.preferred_locale as Locale}`),
        },
    ].flatMap(({ label, value }) => (value ? [{ label, value }] : []));
}

// The form of a new customer, or of the given one.
function customerFields(row?: Customer): RecordCreateDefinition['fields'] {
    return [
        {
            name: 'full_name',
            label: t('customers.name'),
            defaultValue: row?.full_name,
        },
        {
            name: 'customer_code',
            label: t('customers.code'),
            hint: t('customers.code_hint'),
            defaultValue: row?.customer_code,
        },
        {
            name: 'phone',
            label: t('customers.phone'),
            hint: t('customers.phone_hint'),
            defaultValue: row?.phone ?? '',
            optional: true,
        },
        {
            name: 'email',
            label: t('customers.email'),
            hint: t('customers.email_hint'),
            type: 'email',
            defaultValue: row?.email ?? '',
            optional: true,
        },
        {
            name: 'address',
            label: t('customers.address'),
            defaultValue: row?.address ?? '',
            optional: true,
        },
        {
            name: 'preferred_locale',
            label: t('customers.language'),
            hint: t('customers.language_hint'),
            defaultValue: row?.preferred_locale ?? locales[0],
            options: locales.map((code) => ({
                value: code,
                label: t(`organizations.locale.${code}`),
            })),
        },
    ];
}

const createRecord = computed<RecordCreateDefinition | undefined>(() =>
    can('customer.manage')
        ? {
              label: t('customers.add'),
              description: t('customers.add_description'),
              layout: 'sheet',
              fields: customerFields(),
              save: async (values) => {
                  await writeJson(customersUrl, values, 'POST');
              },
          }
        : undefined,
);
</script>

<template>
    <ModuleListing
        ref="listing"
        export-filename="customers.csv"
        :title="t('customers.title')"
        :columns="columns"
        :source="source"
        :row-key="(row) => row.id"
        :create-record="createRecord"
    >
        <template #intro>
            <p class="text-sm text-ink-muted">{{ t('customers.intro') }}</p>
        </template>
        <template #record-details="{ row }">
            <dl class="mt-3 grid gap-3 sm:grid-cols-2">
                <div v-for="detail in moreDetails(row)" :key="detail.label">
                    <dt class="text-field-label text-ink-muted">
                        {{ detail.label }}
                    </dt>
                    <dd class="text-field-output font-medium text-ink">
                        {{ detail.value }}
                    </dd>
                </div>
            </dl>
        </template>
        <template #row-actions="{ row }">
            <RecordChangeButtons
                v-if="can('customer.manage')"
                :record="row.full_name"
                @edit="
                    changes?.edit({
                        url: `${customersUrl}/${row.id}`,
                        label: t('customers.edit'),
                        record: row.full_name,
                        fields: customerFields(row),
                    })
                "
                @status="
                    changes?.changeStatus({
                        url: `${customersUrl}/${row.id}`,
                        record: row.full_name,
                        entity: 'customers',
                        current: row.status,
                    })
                "
                @remove="
                    changes?.remove({
                        url: `${customersUrl}/${row.id}`,
                        title: t('customers.delete_title'),
                        message: t('customers.delete_message').replace(
                            '{customer}',
                            row.full_name,
                        ),
                        done: t('customers.deleted'),
                    })
                "
            />
        </template>
    </ModuleListing>
    <RecordChanges ref="changes" @changed="listing?.reload()" />
</template>
