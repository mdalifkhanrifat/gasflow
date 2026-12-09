<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import PlanVersionItem from './PlanVersionItem.vue';
import { billingIntervals, type Feature, type Plan, textIn } from './plans';

// One plan: its versions by interval (newest first) and, for a catalogue
// manager, the default features a new version starts from.
const props = defineProps<{
    plan: Plan | undefined;
    features: Feature[];
    canManage: boolean;
}>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');

const groups = computed(() =>
    billingIntervals.map((interval) => ({
        interval,
        versions: (props.plan?.versions ?? []).filter(
            (version) => version.billing_interval === interval,
        ),
    })),
);

const defaults = computed(() => {
    const enabled = new Set(
        (props.plan?.templates ?? [])
            .filter((row) => row.enabled)
            .map((row) => row.feature),
    );
    return props.features
        .filter((feature) => enabled.has(feature.code))
        .map((feature) => textIn(feature.description, locale.value));
});

function open(): void {
    dialog.value?.open();
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="plan-sheet-title"
        layout="sheet"
        :title="plan ? textIn(plan.name, locale) : t('plans.title')"
        :description="plan ? textIn(plan.description, locale) : undefined"
    >
        <template v-if="plan">
            <div class="mb-5 flex flex-wrap items-center gap-x-3 gap-y-1">
                <StatusBadge entity="saas_plans" :value="plan.status" />
                <span class="text-sm text-ink-muted">{{ plan.code }}</span>
                <span
                    v-if="plan.running_subscriptions !== undefined"
                    class="text-sm text-ink-muted"
                >
                    {{
                        t('plans.subscribers').replace(
                            '{count}',
                            formatNumber(plan.running_subscriptions, locale),
                        )
                    }}
                </span>
            </div>

            <section
                v-for="group in groups"
                :key="group.interval"
                class="mb-5"
                :aria-labelledby="`plan-versions-${group.interval}`"
            >
                <h3
                    :id="`plan-versions-${group.interval}`"
                    class="mb-2 font-semibold"
                >
                    {{ t(`plans.interval.${group.interval}`) }}
                </h3>
                <ul v-if="group.versions.length" class="grid gap-2">
                    <PlanVersionItem
                        v-for="version in group.versions"
                        :key="version.id"
                        :version="version"
                        :features="features"
                    />
                </ul>
                <p v-else class="text-sm text-ink-muted">
                    {{ t('plans.no_versions') }}
                </p>
            </section>

            <section
                v-if="plan.templates.length"
                class="mb-5"
                aria-labelledby="plan-defaults-title"
            >
                <h3 id="plan-defaults-title" class="font-semibold">
                    {{ t('plans.defaults') }}
                </h3>
                <p class="mb-2 text-xs text-ink-muted">
                    {{ t('plans.defaults_description') }}
                </p>
                <p class="text-sm text-ink">
                    {{
                        defaults.length
                            ? defaults.join(' · ')
                            : t('plans.no_features')
                    }}
                </p>
            </section>

            <div class="flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.close') }}
                </button>
            </div>
        </template>
    </FormDialog>
</template>
