<script setup lang="ts">
import { MessageSquareText } from '@lucide/vue';
import { computed } from 'vue';
import type { RouteLocationRaw } from 'vue-router';
import ModuleListing from '@/components/app/modules/ModuleListing.vue';
import type { TableColumn } from '@/components/app/tables/columns';
import { useLocale } from '@/composables/useLocale';
import { formatDateTime } from '@/lib/format';
import { serverTableSource } from '@/lib/tableQuery';
import { usePricedBuilding } from '../../tariffs/tariffs';
import BillingIntro from '../BillingIntro.vue';
import {
    type CustomerMessage,
    eventLabel,
    messageChannels,
    messageEvents,
} from './messages';

// What the organization told the customers of a building, newest first
// (billing.view). Each opens the bill or receipt it is about.
const props = defineProps<{ building: string }>();
const { t, locale } = useLocale();
const title = computed(() => t('navigation.customer_messages'));
const { record } = usePricedBuilding(props.building, title);
const source = serverTableSource(
    `/api/v1/buildings/${props.building}/customer-messages`,
    (item) => item as CustomerMessage,
);
const columns = computed<TableColumn<CustomerMessage>[]>(() => [
    {
        key: 'customer',
        label: t('module.customer'),
        value: (row) => row.customer ?? '',
    },
    {
        key: 'event',
        label: t('message.event'),
        value: (row) => t(eventLabel(row.event)),
    },
    {
        key: 'channel',
        label: t('message.channel'),
        value: (row) =>
            t(`message.channel.${row.only_logged ? 'logged' : row.channel}`),
    },
    {
        key: 'recipient',
        label: t('message.recipient'),
        value: (row) => row.recipient,
    },
    {
        key: 'created_at',
        label: t('message.when'),
        value: (row) => formatDateTime(row.created_at, locale.value),
        sortable: true,
    },
    {
        key: 'status',
        label: t('module.status'),
        value: (row) => row.status,
        type: 'status',
        statusEntity: 'notifications',
        sortable: true,
    },
    {
        key: 'message',
        label: t('message.text'),
        value: (row) => row.message,
        wrap: true,
    },
]);
const filters = computed(() => [
    {
        key: 'event',
        label: t('message.all_events'),
        options: messageEvents.map((value) => ({
            value,
            label: t(eventLabel(value)),
        })),
    },
    {
        key: 'channel',
        label: t('message.all_channels'),
        options: messageChannels.map((value) => ({
            value,
            label: t(`message.channel.${value}`),
        })),
    },
]);

function about(row: CustomerMessage): RouteLocationRaw | undefined {
    const { building } = props;
    return row.invoice
        ? {
              name: 'building-invoice',
              params: { building, invoice: row.invoice.id },
          }
        : row.payment
          ? {
                name: 'building-payment',
                params: { building, payment: row.payment.id },
            }
          : undefined;
}
</script>

<template>
    <ModuleListing
        export-filename="customer-messages.csv"
        :title="title"
        :columns="columns"
        :source="source"
        :filters="filters"
        :row-key="(row) => String(row.id)"
        :row-link="about"
    >
        <template #intro>
            <BillingIntro
                :building="building"
                :record="record"
                current="customer_messages"
            />
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-sm text-ink-muted">
                    {{ t('message.list_intro') }}
                </p>
                <RouterLink
                    :to="{ name: 'message-settings' }"
                    class="ui-button"
                >
                    <MessageSquareText />
                    {{ t('message.settings_link') }}
                </RouterLink>
            </div>
        </template>
    </ModuleListing>
</template>
