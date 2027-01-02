<script setup lang="ts">
import { Printer } from '@lucide/vue';
import { ref, watch, watchEffect } from 'vue';
import { useRoute } from 'vue-router';
import { ApiError, readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';
import type { PrintedInvoice } from '../billing/billing';
import InvoiceSheet from '../billing/invoices/InvoiceSheet.vue';

// The bill of a link (Phase 10B), for whoever has it. The token is what
// follows the # of the address, so only this page reads it; it goes to the
// API in a header.
const { t } = useLocale();
const route = useRoute();
const bill = ref<PrintedInvoice>();
const state = ref<'loading' | 'ready' | 'closed' | 'error'>('loading');

watchEffect(() => {
    document.title = t('invoice.title') + ' - GasFlow';
});

async function load(): Promise<void> {
    state.value = 'loading';
    bill.value = undefined;
    try {
        bill.value = (
            (await readJson('/api/v1/guest/invoice', undefined, {
                'X-Guest-Link': route.hash.slice(1),
            })) as { data: PrintedInvoice }
        ).data;
        state.value = 'ready';
    } catch (error) {
        state.value =
            error instanceof ApiError && error.status === 404
                ? 'closed'
                : 'error';
    }
}
watch(() => route.hash, load, { immediate: true });

const print = (): void => window.print();
</script>

<template>
    <PublicLayout>
        <main
            class="mx-auto grid w-full max-w-4xl grow content-start gap-4 px-4 py-6 sm:px-6 print:max-w-none print:p-0"
        >
            <template v-if="bill">
                <button
                    type="button"
                    class="ui-button ui-button-primary justify-self-end print:hidden"
                    @click="print"
                >
                    <Printer />
                    {{ t('invoice.print') }}
                </button>
                <InvoiceSheet :bill="bill" />
            </template>
            <template v-else>
                <h1 class="text-page-title font-bold text-ink">
                    {{ t('invoice.title') }}
                </h1>
                <StatePanel
                    v-if="state === 'loading'"
                    state="loading"
                    :title="t('module.loading')"
                />
                <StatePanel
                    v-else-if="state === 'closed'"
                    state="error"
                    :title="t('customer_link.closed')"
                    :description="t('customer_link.ask_again')"
                />
                <StatePanel
                    v-else
                    state="error"
                    :title="t('module.load_failed')"
                >
                    <button type="button" class="ui-button" @click="load">
                        {{ t('module.retry') }}
                    </button>
                </StatePanel>
            </template>
        </main>
    </PublicLayout>
</template>
