<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { ApiValidationError, readJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import type { StatusTone } from '@/config/status';
import AppShell from '@/layouts/AppShell.vue';
import { formatDate, formatNumber } from '@/lib/format';

// The license of this installation: whether GasFlow may work here, until
// when, how much of it is used, and a new one from a file
// (platform.license.manage, Phase 11G).
interface License {
    status: 'active' | 'grace' | 'expired' | 'invalid';
    works: boolean;
    site: string | null;
    usage: {
        kind: 'organizations' | 'buildings' | 'flats' | 'users';
        used: number;
        limit: number | null;
    }[];
    license: {
        number: string;
        licensee: string;
        edition:
            | 'hosted_saas'
            | 'self_hosted'
            | 'internal'
            | 'trial'
            | 'development';
        domains: string[];
        valid_from: string;
        valid_until: string;
        works_until: string;
        features: string[];
    } | null;
}
const url = '/api/v1/platform/license';
const tones: Record<License['status'], StatusTone> = {
    active: 'success',
    grace: 'warning',
    expired: 'danger',
    invalid: 'danger',
};

const { t, locale } = useLocale();
const shown = ref<License>();
const failed = ref(false);
const refused = ref('');
const picker = useTemplateRef<HTMLInputElement>('picker');
watchEffect(() => {
    document.title = t('navigation.licensing') + ' - GasFlow';
});

async function load(): Promise<void> {
    failed.value = false;
    try {
        shown.value = ((await readJson(url)) as { data: License }).data;
    } catch {
        failed.value = true;
    }
}
onMounted(() => void load());

const day = (value: string): string => formatDate(value, locale.value, true);
const facts = computed<[string, string][]>(() => {
    const license = shown.value?.license;
    return license
        ? [
              [t('license.licensee'), license.licensee],
              [t('license.number'), license.number],
              [t('license.edition'), t(`license.editions.${license.edition}`)],
              [t('license.domains'), license.domains.join(', ')],
              [
                  t('license.valid'),
                  `${day(license.valid_from)} – ${day(license.valid_until)}`,
              ],
              [t('license.works_until'), day(license.works_until)],
          ]
        : [];
});

const { busy, write } = useRecordWrite(
    (payload) => (payload as { data: License }).data,
    (next) => {
        shown.value = next;
    },
);
async function install(event: Event): Promise<void> {
    const file = (event.target as HTMLInputElement).files?.[0];
    refused.value = '';
    if (file) {
        await write(
            url,
            { document: await file.text() },
            t('license.installed'),
            {
                onInvalid: (error: ApiValidationError) => {
                    refused.value = error.firstMessage ?? '';
                },
            },
        );
    }
    // The same file may be chosen again.
    if (picker.value) {
        picker.value.value = '';
    }
}
</script>

<template>
    <AppShell :page-label="t('navigation.licensing')">
        <div class="grid min-w-0 gap-4">
            <PageHeading :title="t('navigation.licensing')" />
            <StatePanel
                v-if="failed"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <StatePanel
                v-else-if="!shown"
                state="loading"
                :title="t('module.loading')"
            />
            <template v-else>
                <DashboardPanel
                    :title="t('license.this_site')"
                    :subtitle="shown.site ?? undefined"
                >
                    <template #action>
                        <UiBadge :tone="tones[shown.status]">
                            {{ t(`license.status.${shown.status}`) }}
                        </UiBadge>
                    </template>
                    <div class="grid gap-4 px-4 pb-4 text-sm">
                        <p>{{ t(`license.meaning.${shown.status}`) }}</p>
                        <dl
                            v-if="facts.length"
                            class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"
                        >
                            <div v-for="[label, value] in facts" :key="label">
                                <dt class="text-xs text-ink-muted">
                                    {{ label }}
                                </dt>
                                <dd class="font-medium break-words">
                                    {{ value }}
                                </dd>
                            </div>
                        </dl>
                    </div>
                </DashboardPanel>
                <DashboardPanel
                    :title="t('license.usage')"
                    :subtitle="t('license.usage_detail')"
                >
                    <dl
                        class="grid grid-cols-2 gap-3 px-4 pb-4 text-sm lg:grid-cols-4"
                    >
                        <div v-for="item in shown.usage" :key="item.kind">
                            <dt class="text-xs text-ink-muted">
                                {{ t(`license.kind.${item.kind}`) }}
                            </dt>
                            <dd class="font-medium tabular-nums">
                                {{ formatNumber(item.used, locale) }} /
                                {{
                                    item.limit === null
                                        ? t('license.no_limit')
                                        : formatNumber(item.limit, locale)
                                }}
                            </dd>
                        </div>
                    </dl>
                </DashboardPanel>
                <DashboardPanel
                    :title="t('license.install')"
                    :subtitle="t('license.install_detail')"
                >
                    <div class="grid justify-items-start gap-2 px-4 pb-4">
                        <label
                            class="ui-button cursor-pointer focus-within:outline-2"
                        >
                            {{ t('license.choose') }}
                            <input
                                ref="picker"
                                type="file"
                                accept=".json,application/json"
                                class="sr-only"
                                :disabled="busy"
                                @change="install"
                            />
                        </label>
                        <p
                            v-if="refused"
                            role="alert"
                            class="text-sm text-danger"
                        >
                            {{ refused }}
                        </p>
                    </div>
                </DashboardPanel>
            </template>
        </div>
    </AppShell>
</template>
