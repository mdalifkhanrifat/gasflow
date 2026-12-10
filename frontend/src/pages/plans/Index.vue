<script setup lang="ts">
import { Plus } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import AppShell from '@/layouts/AppShell.vue';
import PlanCard from './PlanCard.vue';
import PlanDialog from './PlanDialog.vue';
import PlanSheet from './PlanSheet.vue';
import PlanViews from './PlanViews.vue';
import { dataOf, type Feature, type Plan, plansOf } from './plans';

// Plans and feature entitlements (D75): every signed-in user reads the
// offered plans, a catalogue manager (platform.catalogue.manage) also sees
// drafts and changes them. A building's features follow the version it runs
// on; the server checks every entitlement again.
const { t } = useLocale();
const { can } = useCan();
const canManage = computed(() => can('platform.catalogue.manage'));
const plans = ref<Plan[]>([]);
const features = ref<Feature[]>([]);
const state = ref<'loading' | 'error' | 'ready'>('loading');
const selectedCode = ref<string>();
const selected = computed(() =>
    plans.value.find((plan) => plan.code === selectedCode.value),
);
const sheet = useTemplateRef('sheet');
const planDialog = useTemplateRef('planDialog');

watchEffect(() => {
    document.title = t('plans.title') + ' - GasFlow';
});

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        const [planPayload, featurePayload] = await Promise.all([
            readJson('/api/v1/plans'),
            readJson('/api/v1/features'),
        ]);
        plans.value = plansOf(planPayload);
        features.value = dataOf<Feature[]>(featurePayload);
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}

function open(plan: Plan): void {
    selectedCode.value = plan.code;
    sheet.value?.open();
}

// Every write answers with the whole plan: put it in its place.
function changed(plan: Plan): void {
    plans.value = plans.value.some((row) => row.code === plan.code)
        ? plans.value.map((row) => (row.code === plan.code ? plan : row))
        : [...plans.value, plan];
}

// A new plan opens at once, to give it its first version.
function saved(plan: Plan): void {
    const isNew = !plans.value.some((row) => row.code === plan.code);
    changed(plan);
    if (isNew) {
        open(plan);
    }
}

onMounted(load);
</script>

<template>
    <AppShell :page-label="t('plans.title')">
        <div class="grid gap-4">
            <PageHeading
                :eyebrow="t('plans.eyebrow')"
                :title="t('plans.title')"
                :description="t('plans.description')"
            >
                <button
                    v-if="canManage"
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="planDialog?.open()"
                >
                    <Plus />
                    {{ t('plans.new_plan') }}
                </button>
            </PageHeading>
            <PlanViews current="plans" />

            <StatePanel
                v-if="state === 'loading'"
                state="loading"
                :title="t('module.loading')"
            />
            <StatePanel
                v-else-if="state === 'error'"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <StatePanel
                v-else-if="!plans.length"
                state="empty"
                :title="t('plans.none')"
            />
            <div
                v-else
                class="grid items-stretch gap-3.5 sm:grid-cols-2 xl:grid-cols-4"
            >
                <PlanCard
                    v-for="plan in plans"
                    :key="plan.code"
                    :plan="plan"
                    :features="features"
                    :can-manage="canManage"
                    @open="open(plan)"
                />
            </div>

            <p
                v-if="state === 'ready'"
                class="rounded-panel border border-line bg-surface-muted px-4 py-3 text-sm text-ink-muted"
            >
                {{ t('plans.entitlement_note') }}
            </p>
        </div>

        <PlanSheet
            ref="sheet"
            :plan="selected"
            :features="features"
            :can-manage="canManage"
            @changed="changed"
            @edit-names="planDialog?.open($event)"
        />
        <PlanDialog
            v-if="canManage"
            ref="planDialog"
            :features="features"
            @saved="saved"
        />
    </AppShell>
</template>
