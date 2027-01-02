<script setup lang="ts">
import { Download, Printer } from '@lucide/vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useLocale } from '@/composables/useLocale';
import AppShell from '@/layouts/AppShell.vue';
import { downloadCsv } from '@/lib/downloadCsv';
import type { ReportMeta } from './useReport';

// The frame of a money report: the reports as tabs, what to choose, the
// download and the print, and the sheet that is printed.
const props = defineProps<{
    title: string;
    subtitle: string;
    state: 'loading' | 'error' | 'ready';
    meta?: ReportMeta;
    building: string;
    filename: string;
    csv: () => readonly (readonly string[])[];
}>();
const emit = defineEmits<{ building: [id: string]; retry: [] }>();
const { t } = useLocale();
const pages = [
    ['report.cash_book', 'reports'],
    ['report.arrears', 'report-arrears'],
] as const;
const download = (): void => downloadCsv(props.filename, props.csv());
const print = (): void => window.print();
</script>

<template>
    <AppShell :page-label="title">
        <div class="grid min-w-0 gap-4">
            <nav
                class="detail-tabs print:hidden"
                :aria-label="t('navigation.reports')"
            >
                <RouterLink
                    v-for="[label, name] in pages"
                    :key="name"
                    :to="{ name }"
                    class="detail-tab inline-flex items-center"
                    :aria-current="$route.name === name ? 'page' : undefined"
                >
                    {{ t(label) }}
                </RouterLink>
            </nav>
            <StatePanel
                v-if="state === 'loading'"
                state="loading"
                :title="t('module.loading')"
            />
            <StatePanel
                v-else-if="state === 'error' || !meta"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="emit('retry')">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <template v-else>
                <div class="flex flex-wrap items-center gap-2 print:hidden">
                    <slot name="choices" />
                    <NativeSelect
                        :model-value="building"
                        :aria-label="t('buildings.title')"
                        @update:model-value="emit('building', String($event))"
                    >
                        <option value="">
                            {{ t('topbar.all_buildings') }}
                        </option>
                        <option
                            v-for="option in meta.buildings"
                            :key="option.id"
                            :value="option.id"
                        >
                            {{ option.name }}
                        </option>
                    </NativeSelect>
                    <div class="ms-auto flex flex-wrap gap-2">
                        <button
                            type="button"
                            class="ui-button"
                            @click="download"
                        >
                            <Download />
                            {{ t('module.export') }}
                        </button>
                        <button type="button" class="ui-button" @click="print">
                            <Printer />
                            {{ t('invoice.print') }}
                        </button>
                    </div>
                </div>
                <article
                    class="invoice-sheet min-w-0 rounded-panel border border-line bg-surface text-ink shadow-panel print:rounded-none print:border-0 print:shadow-none"
                >
                    <header class="border-b border-line p-4 sm:p-6 print:p-4">
                        <h1 class="text-page-title font-bold">{{ title }}</h1>
                        <p class="mt-1 text-xs text-ink-muted">
                            {{ meta.organization }} ·
                            {{
                                meta.buildings.find(
                                    (option) => option.id === building,
                                )?.name ?? t('topbar.all_buildings')
                            }}
                            · {{ subtitle }}
                        </p>
                    </header>
                    <slot />
                </article>
            </template>
        </div>
    </AppShell>
</template>
