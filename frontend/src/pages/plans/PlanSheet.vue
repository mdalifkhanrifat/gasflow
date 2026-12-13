<script setup lang="ts">
import { Archive, PencilLine, Plus, Send, Trash2 } from '@lucide/vue';
import { computed, ref, useTemplateRef, watch } from 'vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import PlanVersionItem from './PlanVersionItem.vue';
import VersionDialog from './VersionDialog.vue';
import {
    billingIntervals,
    type Feature,
    type Plan,
    type PlanVersion,
    planUrl,
    textIn,
    versionUrl,
} from './plans';
import { usePlanWrites } from './usePlanWrites';

// One plan: its versions by interval (newest first) and the default features
// a new version starts from. A catalogue manager also renames it, offers a
// draft plan, retires an offered one and switches the defaults until then.
const props = defineProps<{
    plan: Plan | undefined;
    features: Feature[];
    canManage: boolean;
}>();
const emit = defineEmits<{ changed: [plan: Plan]; editNames: [plan: Plan] }>();
const { t, locale } = useLocale();
const dialog = useTemplateRef('dialog');
const confirm = useTemplateRef('confirm');
const versionDialog = useTemplateRef('versionDialog');
const { busy, write } = usePlanWrites((plan) => emit('changed', plan));
const chosenDefaults = ref<string[]>([]);

const groups = computed(() =>
    billingIntervals.map((interval) => ({
        interval,
        versions: (props.plan?.versions ?? []).filter(
            (version) => version.billing_interval === interval,
        ),
        // One draft per interval at a time: edit it rather than open another.
        hasDraft: (props.plan?.versions ?? []).some(
            (version) =>
                version.billing_interval === interval &&
                version.status === 'draft',
        ),
    })),
);

const savedDefaults = computed(() =>
    (props.plan?.templates ?? [])
        .filter((row) => row.enabled)
        .map((row) => row.feature),
);

const defaultLabels = computed(() =>
    props.features
        .filter((feature) => savedDefaults.value.includes(feature.code))
        .map((feature) => textIn(feature.description, locale.value)),
);

const canEditDefaults = computed(
    () => props.canManage && props.plan?.status !== 'retired',
);

const defaultsChanged = computed(
    () =>
        chosenDefaults.value.length !== savedDefaults.value.length ||
        chosenDefaults.value.some(
            (code) => !savedDefaults.value.includes(code),
        ),
);

watch(savedDefaults, (codes) => (chosenDefaults.value = [...codes]), {
    immediate: true,
});

const name = computed(() =>
    props.plan ? textIn(props.plan.name, locale.value) : '',
);

async function moveTo(status: 'active' | 'retired'): Promise<void> {
    const plan = props.plan;
    if (
        !plan ||
        !(await confirm.value?.ask({
            title: t(`plans.move.${status}.title`).replace(
                '{plan}',
                name.value,
            ),
            message: t(`plans.move.${status}.message`),
            confirm: t(`plans.move.${status}.confirm`),
            danger: status === 'retired',
        }))
    ) {
        return;
    }
    await write(
        planUrl(plan, '/status'),
        { status },
        t(`plans.move.${status}.done`),
    );
}

// Offer or retire a version, or discard a draft, after asking.
async function changeVersion(
    version: PlanVersion,
    change: 'active' | 'retired' | 'discard',
): Promise<void> {
    const plan = props.plan;
    if (
        !plan ||
        !(await confirm.value?.ask({
            title: t(`plans.version.${change}.title`).replace(
                '{number}',
                formatNumber(version.version_no, locale.value),
            ),
            message: t(`plans.version.${change}.message`),
            confirm: t(`plans.version.${change}.confirm`),
            danger: change !== 'active',
        }))
    ) {
        return;
    }
    await (change === 'discard'
        ? write(
              versionUrl(plan, version),
              {},
              t('plans.version.discard.done'),
              'DELETE',
          )
        : write(
              versionUrl(plan, version, '/status'),
              { status: change },
              t(`plans.version.${change}.done`),
          ));
}

async function saveDefaults(): Promise<void> {
    if (!props.plan) {
        return;
    }
    await write(
        planUrl(props.plan, '/templates'),
        {
            features: props.features.map((feature) => ({
                feature: feature.code,
                enabled: chosenDefaults.value.includes(feature.code),
            })),
        },
        t('plans.defaults_saved'),
    );
}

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

            <div v-if="canManage" class="mb-5 flex flex-wrap gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="emit('editNames', plan)"
                >
                    <PencilLine />
                    {{ t('plans.edit_names') }}
                </button>
                <button
                    v-if="plan.status === 'draft'"
                    type="button"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                    @click="moveTo('active')"
                >
                    <Send />
                    {{ t('plans.move.active.confirm') }}
                </button>
                <button
                    v-else-if="plan.status === 'active'"
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="moveTo('retired')"
                >
                    <Archive />
                    {{ t('plans.move.retired.confirm') }}
                </button>
            </div>

            <section
                v-for="group in groups"
                :key="group.interval"
                class="mb-5"
                :aria-labelledby="`plan-versions-${group.interval}`"
            >
                <div
                    class="mb-2 flex flex-wrap items-center justify-between gap-2"
                >
                    <h3
                        :id="`plan-versions-${group.interval}`"
                        class="font-semibold"
                    >
                        {{ t(`plans.interval.${group.interval}`) }}
                    </h3>
                    <button
                        v-if="
                            canManage &&
                            plan.status !== 'retired' &&
                            !group.hasDraft
                        "
                        type="button"
                        class="ui-button"
                        @click="versionDialog?.openNew(group.interval)"
                    >
                        <Plus />
                        {{ t('plans.version.new') }}
                    </button>
                </div>
                <ul v-if="group.versions.length" class="grid gap-2">
                    <PlanVersionItem
                        v-for="version in group.versions"
                        :key="version.id"
                        :version="version"
                        :features="features"
                        :with-history="canManage"
                    >
                        <template
                            v-if="canManage && version.status === 'draft'"
                        >
                            <button
                                type="button"
                                class="ui-button"
                                @click="versionDialog?.openDraft(version)"
                            >
                                <PencilLine />
                                {{ t('plans.version.edit') }}
                            </button>
                            <button
                                type="button"
                                class="ui-button ui-button-primary"
                                :disabled="busy"
                                @click="changeVersion(version, 'active')"
                            >
                                <Send />
                                {{ t('plans.version.active.confirm') }}
                            </button>
                            <button
                                type="button"
                                class="ui-button"
                                :disabled="busy"
                                @click="changeVersion(version, 'discard')"
                            >
                                <Trash2 />
                                {{ t('plans.version.discard.confirm') }}
                            </button>
                        </template>
                        <button
                            v-else-if="canManage && version.status === 'active'"
                            type="button"
                            class="ui-button"
                            :disabled="busy"
                            @click="changeVersion(version, 'retired')"
                        >
                            <Archive />
                            {{ t('plans.version.retired.confirm') }}
                        </button>
                    </PlanVersionItem>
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
                <form
                    v-if="canEditDefaults"
                    class="grid gap-2"
                    @submit.prevent="saveDefaults"
                >
                    <label
                        v-for="feature in features"
                        :key="feature.code"
                        class="flex items-center gap-2 text-sm text-ink"
                    >
                        <input
                            v-model="chosenDefaults"
                            type="checkbox"
                            class="ui-checkbox"
                            :value="feature.code"
                        />
                        {{ textIn(feature.description, locale) }}
                    </label>
                    <div>
                        <button
                            type="submit"
                            class="ui-button"
                            :disabled="busy || !defaultsChanged"
                        >
                            {{ t('plans.save_defaults') }}
                        </button>
                    </div>
                </form>
                <p v-else class="text-sm text-ink">
                    {{
                        defaultLabels.length
                            ? defaultLabels.join(' · ')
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
    <VersionDialog
        v-if="canManage && plan"
        ref="versionDialog"
        :plan="plan"
        :features="features"
        @changed="emit('changed', $event)"
    />
    <ConfirmDialog ref="confirm" title-id="plan-confirm-title" />
</template>
