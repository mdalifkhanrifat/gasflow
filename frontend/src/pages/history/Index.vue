<script setup lang="ts">
import { computed } from 'vue';
import RecordTimeline, {
    type TimelineEntry,
} from '@/components/app/detail/RecordTimeline.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useHistoryText } from '@/composables/useHistoryText';
import { useLocale } from '@/composables/useLocale';
import AppShell from '@/layouts/AppShell.vue';
import { formatMonth, formatNumber } from '@/lib/format';
import {
    type OrganizationChange,
    useOrganizationHistory,
} from './useOrganizationHistory';

// Who changed what and when in the whole organization (audit.view, Phase
// 11D), the latest first. What one action did to many records of a kind (a
// month of bills) is one entry.
const SHOWN = 3;
const { t, locale } = useLocale();
const { listedChanges, shown, changeText, title, detail } = useHistoryText();
const { entries, meta, loading, failed, hasMore, more, chosen, choose } =
    useOrganizationHistory();
const word = (key: string): string =>
    t(key as Parameters<typeof t>[0]) || key.split('.').at(-1)!;

function nameOf(entry: OrganizationChange): string {
    const name = entry.name ?? '';
    return /^\d{4}-\d{2}$/.test(name)
        ? formatMonth(name, locale.value)
        : name && shown(name);
}
const changesOf = (entry: OrganizationChange): string[] =>
    listedChanges(entry).map((change) => changeText(change, entry.operation));

const timeline = computed<TimelineEntry[]>(() => {
    const actions = new Map<string, OrganizationChange[]>();
    for (const entry of entries.value) {
        // All changes of one action have the same time (to the second).
        const key = [
            entry.at,
            entry.entity,
            title(entry, entry.entity),
            entry.changed_by,
        ].join('|');
        actions.set(key, [...(actions.get(key) ?? []), entry]);
    }
    return [...actions].map(([key, same]) => {
        const entry = same[0]!;
        const kind = word(`history.entity.${entry.entity}`);
        const buildings = new Set(same.map((one) => one.building));
        const building = buildings.size === 1 ? entry.building : null;
        const lines =
            same.length === 1
                ? changesOf(entry)
                : same.map((one) =>
                      [nameOf(one), changesOf(one).join(', ')]
                          .filter(Boolean)
                          .join(' — '),
                  );
        const named =
            same.length === 1
                ? [kind, nameOf(entry)].filter(Boolean).join(' ')
                : t('history.many')
                      .replace('{kind}', () => kind)
                      .replace(
                          '{count}',
                          formatNumber(same.length, locale.value),
                      );
        return {
            key,
            at: entry.at,
            title: `${named}: ${title(entry, entry.entity)}`,
            detail: [building, detail(entry)].filter(Boolean).join(' · '),
            lines: [
                ...(entry.reason
                    ? [
                          t('history.reason').replace(
                              '{reason}',
                              () => entry.reason!,
                          ),
                      ]
                    : []),
                ...(same.length === 1 ? lines : lines.slice(0, SHOWN)),
            ],
            more:
                same.length > SHOWN
                    ? {
                          title: t('history.further').replace(
                              '{count}',
                              formatNumber(same.length - SHOWN, locale.value),
                          ),
                          lines: lines.slice(SHOWN),
                      }
                    : undefined,
        };
    });
});
</script>

<template>
    <AppShell :page-label="t('navigation.audit')">
        <div class="grid min-w-0 gap-4">
            <header>
                <h1 class="text-page-title font-bold">
                    {{ t('navigation.audit') }}
                </h1>
                <p class="mt-1 text-sm text-ink-muted">
                    {{ t('history.subtitle') }}
                </p>
            </header>
            <div class="grid grid-cols-2 items-end gap-2 sm:flex sm:flex-wrap">
                <NativeSelect
                    :model-value="chosen('area')"
                    :aria-label="t('history.area')"
                    @update:model-value="choose('area', String($event))"
                >
                    <option value="">{{ t('history.all_areas') }}</option>
                    <option
                        v-for="area in meta?.areas ?? []"
                        :key="area"
                        :value="area"
                    >
                        {{ word(`history.areas.${area}`) }}
                    </option>
                </NativeSelect>
                <NativeSelect
                    :model-value="chosen('person')"
                    :aria-label="t('history.person')"
                    @update:model-value="choose('person', String($event))"
                >
                    <option value="">{{ t('history.all_people') }}</option>
                    <option
                        v-for="person in meta?.people ?? []"
                        :key="person.id"
                        :value="person.id"
                    >
                        {{ person.name }}
                    </option>
                </NativeSelect>
                <label
                    v-for="key in ['from', 'to'] as const"
                    :key="key"
                    class="grid gap-1 text-xs text-ink-muted sm:flex sm:items-center sm:gap-2"
                >
                    {{ t(`history.${key}`) }}
                    <UiInput
                        type="date"
                        :model-value="chosen(key)"
                        @change="
                            choose(
                                key,
                                ($event.target as HTMLInputElement).value,
                            )
                        "
                    />
                </label>
            </div>
            <section
                class="min-w-0 text-sm"
                :aria-label="t('navigation.audit')"
            >
                <RecordTimeline v-if="timeline.length" :entries="timeline" />
                <StatePanel
                    v-if="loading && !timeline.length"
                    state="loading"
                    :title="t('module.loading')"
                />
                <StatePanel
                    v-else-if="failed"
                    state="error"
                    :title="t('history.load_failed')"
                >
                    <button type="button" class="ui-button" @click="more">
                        {{ t('module.retry') }}
                    </button>
                </StatePanel>
                <button
                    v-else-if="hasMore"
                    type="button"
                    class="ui-button mt-4"
                    :disabled="loading"
                    @click="more"
                >
                    {{ t(loading ? 'module.loading' : 'history.more') }}
                </button>
                <p v-else-if="!timeline.length" class="text-ink-muted">
                    {{ t('history.empty') }}
                </p>
            </section>
        </div>
    </AppShell>
</template>
