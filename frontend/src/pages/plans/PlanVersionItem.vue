<script setup lang="ts">
import { computed } from 'vue';
import RecordHistory from '@/components/app/detail/RecordHistory.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatDate, formatMoney, formatNumber } from '@/lib/format';
import { type Feature, type PlanVersion, textIn } from './plans';

// One price of a plan: number, status, price, the days it is sold, trial,
// subscribers and the features it sells, and its history for a catalogue
// manager. Actions go in the default slot.
const props = defineProps<{
    version: PlanVersion;
    features: Feature[];
    withHistory?: boolean;
}>();
const { t, locale } = useLocale();

const price = computed(() =>
    formatMoney(
        Number(props.version.price),
        locale.value,
        props.version.currency,
    ),
);

const days = computed(() => {
    const from = formatDate(props.version.effective_from, locale.value, true);
    return props.version.effective_to
        ? t('plans.days_between')
              .replace('{from}', from)
              .replace(
                  '{to}',
                  formatDate(props.version.effective_to, locale.value, true),
              )
        : t('plans.days_from').replace('{from}', from);
});

const sold = computed(() => {
    const labels = new Map(
        props.features.map((feature) => [
            feature.code,
            textIn(feature.description, locale.value),
        ]),
    );
    return props.version.features
        .filter((row) => row.enabled)
        .map((row) => {
            const label = labels.get(row.feature) ?? row.feature;
            return row.limit === null
                ? label
                : `${label} (${t('plans.limit').replace('{limit}', formatNumber(row.limit, locale.value))})`;
        });
});
</script>

<template>
    <li class="rounded-panel border border-line px-4 py-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <p class="font-medium text-ink">
                {{
                    t('plans.version_no').replace(
                        '{number}',
                        formatNumber(version.version_no, locale),
                    )
                }}
            </p>
            <StatusBadge
                entity="plan_versions"
                :value="version.status"
                compact
            />
        </div>
        <p class="mt-1 text-sm">
            <span class="font-semibold text-ink">{{ price }}</span>
            <span class="text-ink-muted">
                · {{ days }}
                <template v-if="version.trial_days">
                    ·
                    {{
                        t('plans.trial_days').replace(
                            '{days}',
                            formatNumber(version.trial_days, locale),
                        )
                    }}
                </template>
                <template v-if="version.running_subscriptions !== undefined">
                    ·
                    {{
                        t('plans.subscribers').replace(
                            '{count}',
                            formatNumber(version.running_subscriptions, locale),
                        )
                    }}
                </template>
            </span>
        </p>
        <p class="mt-1 text-xs text-ink-muted">
            {{ sold.length ? sold.join(' · ') : t('plans.no_features') }}
        </p>
        <div v-if="$slots.default" class="mt-3 flex flex-wrap gap-2">
            <slot />
        </div>
        <RecordHistory
            v-if="withHistory"
            class="mt-3"
            type="plan-version"
            :record="version"
        />
    </li>
</template>
