<script setup lang="ts">
import { ArrowRight, Check, Minus } from '@lucide/vue';
import { computed } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatMoney, formatNumber } from '@/lib/format';
import {
    billingIntervals,
    type Feature,
    featuresShown,
    offeredVersion,
    type Plan,
    textIn,
} from './plans';

// One package of the catalogue: its price per interval today and which
// features it sells, with the way into its versions.
const props = defineProps<{
    plan: Plan;
    features: Feature[];
    canManage: boolean;
}>();
const emit = defineEmits<{ open: [] }>();
const { t, locale } = useLocale();

const prices = computed(() =>
    billingIntervals.flatMap((interval) => {
        const version = offeredVersion(props.plan, interval);
        return version
            ? [
                  {
                      interval,
                      text:
                          formatMoney(
                              Number(version.price),
                              locale.value,
                              version.currency,
                          ) +
                          ' ' +
                          t(`plans.per.${interval}`),
                  },
              ]
            : [];
    }),
);

const shown = computed(() => featuresShown(props.plan));

// Nothing the reader may see says what the plan sells: no list at all,
// rather than every feature shown as not included.
const rows = computed(() => {
    if (!shown.value) {
        return [];
    }
    const sold = new Map(shown.value.features.map((row) => [row.feature, row]));
    return props.features.map((feature) => {
        const row = sold.get(feature.code);
        return {
            code: feature.code,
            label: textIn(feature.description, locale.value),
            included: row?.enabled ?? false,
            limit: row?.enabled ? row.limit : null,
        };
    });
});
</script>

<template>
    <article
        class="flex min-w-0 flex-col rounded-panel border border-line bg-surface p-4 shadow-panel"
    >
        <header class="flex items-start justify-between gap-2">
            <h2 class="text-panel-title font-semibold text-ink">
                {{ textIn(plan.name, locale) }}
            </h2>
            <StatusBadge entity="saas_plans" :value="plan.status" compact />
        </header>
        <p class="mt-1 min-h-10 text-sm text-ink-muted">
            {{ textIn(plan.description, locale) }}
        </p>

        <div class="mt-3">
            <p
                v-for="price in prices"
                :key="price.interval"
                class="font-semibold text-ink"
            >
                {{ price.text }}
            </p>
            <p v-if="!prices.length" class="text-sm text-ink-muted">
                {{ t('plans.not_offered') }}
            </p>
        </div>

        <p
            v-if="shown && shown.source !== 'version'"
            class="mt-3 text-xs text-ink-muted"
        >
            {{ t(`plans.features_from.${shown.source}`) }}
        </p>
        <ul class="mt-2 grow">
            <li
                v-for="row in rows"
                :key="row.code"
                class="flex items-center justify-between gap-3 border-t border-line py-2 text-sm"
            >
                <span class="min-w-0 text-ink">{{ row.label }}</span>
                <span
                    class="flex shrink-0 items-center gap-1 font-semibold"
                    :class="row.included ? 'text-success' : 'text-ink-muted'"
                >
                    <component :is="row.included ? Check : Minus" />
                    {{
                        row.limit !== null
                            ? t('plans.limit').replace(
                                  '{limit}',
                                  formatNumber(row.limit, locale),
                              )
                            : t(
                                  row.included
                                      ? 'plans.included'
                                      : 'plans.not_included',
                              )
                    }}
                </span>
            </li>
        </ul>

        <footer class="mt-3 flex flex-wrap items-center justify-between gap-2">
            <span
                v-if="plan.running_subscriptions !== undefined"
                class="text-xs text-ink-muted"
            >
                {{
                    t('plans.subscribers').replace(
                        '{count}',
                        formatNumber(plan.running_subscriptions, locale),
                    )
                }}
            </span>
            <button
                type="button"
                class="ui-button ms-auto"
                :aria-label="
                    t(
                        canManage ? 'plans.manage_plan' : 'plans.view_plan',
                    ).replace('{plan}', textIn(plan.name, locale))
                "
                @click="emit('open')"
            >
                {{ t(canManage ? 'plans.manage' : 'plans.details') }}
                <ArrowRight />
            </button>
        </footer>
    </article>
</template>
