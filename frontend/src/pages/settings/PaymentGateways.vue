<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed, onMounted, ref, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import { useLocale } from '@/composables/useLocale';
import AppShell from '@/layouts/AppShell.vue';
import GatewayForm from './GatewayForm.vue';
import { type Gateway, gatewaysUrl } from './gateways';

// The accounts of the organization that take online payments
// (payment_gateway.manage, Phase 10D), one per provider.
const { t } = useLocale();
const gateways = ref<Gateway[]>();
const failed = ref(false);
const title = computed(() => t('navigation.payment_gateways'));

watchEffect(() => {
    document.title = title.value + ' - GasFlow';
});

async function load(): Promise<void> {
    failed.value = false;
    try {
        gateways.value = (
            (await readJson(gatewaysUrl)) as { data: Gateway[] }
        ).data;
    } catch {
        failed.value = true;
    }
}
onMounted(() => void load());
</script>

<template>
    <AppShell :page-label="title">
        <div class="grid min-w-0 gap-4">
            <div>
                <RouterLink :to="{ name: 'settings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('navigation.settings') }}
                </RouterLink>
            </div>
            <PageHeading :title="title" :description="t('gateway.intro')" />
            <StatePanel
                v-if="failed"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <template v-else-if="gateways">
                <p
                    class="rounded-panel border border-line bg-surface p-3 text-sm text-ink"
                >
                    {{ t('gateway.sandbox_only') }}
                </p>
                <div class="grid min-w-0 items-start gap-3.5 lg:grid-cols-2">
                    <GatewayForm
                        v-for="gateway in gateways"
                        :key="gateway.provider"
                        :gateway="gateway"
                    />
                </div>
            </template>
        </div>
    </AppShell>
</template>
