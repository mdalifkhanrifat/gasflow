<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatNumber } from '@/lib/format';
import {
    type BillingInterval,
    billingIntervals,
    dataOf,
    type Feature,
    type Plan,
    type PlanVersion,
    planUrl,
    textIn,
    today,
    versionUrl,
} from './plans';

// A plan's price (platform.catalogue.manage, D75-5). A new version is a
// draft: its interval, first day and what it copies (the latest version of
// the interval by default, a given one, or the defaults); the version it
// follows ends the day before. A draft then takes its price, currency, trial
// days, first day and features with their limits, until it is offered.
const props = defineProps<{ plan: Plan; features: Feature[] }>();
const emit = defineEmits<{ changed: [plan: Plan] }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const busy = ref(false);
// Null while opening a new version; the draft's id once it exists.
const draftId = ref<number | null>(null);
const interval = ref<BillingInterval>('monthly');
const effectiveFrom = ref('');
const copyFrom = ref('');
const price = ref<string | number>('');
const currency = ref('');
const trialDays = ref<string | number>('');
const enabled = ref<string[]>([]);
const limits = ref<Record<string, string | number>>({});

const draft = computed(() =>
    props.plan.versions.find((version) => version.id === draftId.value),
);

// What a new version may copy: the versions of its interval.
const copyChoices = computed(() =>
    props.plan.versions.filter(
        (version) => version.billing_interval === interval.value,
    ),
);

// Nothing of the interval to copy yet: the defaults.
watch(copyChoices, (choices) => {
    if (!choices.length && copyFrom.value === '') {
        copyFrom.value = 'template';
    }
});

const title = computed(() =>
    draft.value
        ? t('plans.version.edit_title').replace(
              '{number}',
              formatNumber(draft.value.version_no, locale.value),
          )
        : t('plans.version.new_title'),
);

function firstOfNextMonth(): string {
    const now = new Date();
    return new Date(
        now.getFullYear(),
        now.getMonth() + 1,
        1,
    ).toLocaleDateString('en-CA');
}

function fill(version: PlanVersion): void {
    draftId.value = version.id;
    interval.value = version.billing_interval;
    effectiveFrom.value = version.effective_from;
    price.value = version.price;
    currency.value = version.currency;
    trialDays.value = String(version.trial_days);
    enabled.value = version.features
        .filter((row) => row.enabled)
        .map((row) => row.feature);
    limits.value = Object.fromEntries(
        version.features.map((row) => [
            row.feature,
            row.limit?.toString() ?? '',
        ]),
    );
}

// A new draft for the interval; the first day defaults to today for the
// first version and to the next month's first day for a new price.
async function openNew(chosen: BillingInterval): Promise<void> {
    draftId.value = null;
    interval.value = chosen;
    const hasVersion = props.plan.versions.some(
        (version) => version.billing_interval === chosen,
    );
    effectiveFrom.value = hasVersion ? firstOfNextMonth() : today();
    copyFrom.value = hasVersion ? '' : 'template';
    price.value = '';
    currency.value = '';
    trialDays.value = '';
    clear();
    await nextTick();
    dialog.value?.open();
}

async function openDraft(version: PlanVersion): Promise<void> {
    fill(version);
    clear();
    await nextTick();
    dialog.value?.open();
}

// A number input's model is a number once typed in (Vue casts it).
function text(value: string | number | undefined): string {
    return String(value ?? '').trim();
}

function optional(value: string | number | undefined): string | null {
    return text(value) === '' ? null : text(value);
}

async function submit(): Promise<void> {
    clear();
    busy.value = true;
    try {
        if (draft.value) {
            await saveDraft(draft.value);
        } else {
            await openVersion();
        }
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            notify(t('module.save_failed'), 'danger');
        }
    } finally {
        busy.value = false;
    }
}

// Opens the draft and stays open on it, for its features.
async function openVersion(): Promise<void> {
    const plan = dataOf<Plan>(
        await writeJson(
            planUrl(props.plan, '/versions'),
            {
                billing_interval: interval.value,
                effective_from: effectiveFrom.value,
                copy_from: optional(copyFrom.value),
                price: optional(price.value),
                currency: optional(currency.value)?.toUpperCase() ?? null,
                trial_days: optional(trialDays.value),
            },
            'POST',
        ),
    );
    emit('changed', plan);
    const opened = plan.versions.find(
        (version) =>
            version.billing_interval === interval.value &&
            version.status === 'draft',
    );
    if (opened) {
        fill(opened);
    }
    notify(t('plans.version.opened'));
}

async function saveDraft(version: PlanVersion): Promise<void> {
    const plan = dataOf<Plan>(
        await writeJson(versionUrl(props.plan, version), {
            price: text(price.value),
            currency: text(currency.value).toUpperCase(),
            trial_days: text(trialDays.value) || '0',
            effective_from: effectiveFrom.value,
            features: props.features.map((feature) => ({
                feature: feature.code,
                enabled: enabled.value.includes(feature.code),
                limit:
                    feature.is_limitable && enabled.value.includes(feature.code)
                        ? optional(limits.value[feature.code])
                        : null,
            })),
        }),
    );
    emit('changed', plan);
    dialog.value?.close();
    notify(t('plans.version.saved'));
}

defineExpose({ openNew, openDraft });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="plan-version-title"
        layout="sheet"
        :title="title"
        :description="textIn(plan.name, locale)"
    >
        <form ref="form" class="grid gap-4" novalidate @submit.prevent="submit">
            <FormField
                v-if="!draft"
                v-slot="{ control }"
                :label="t('plans.version.interval')"
                :error="errors.billing_interval"
                required
            >
                <NativeSelect
                    v-bind="control"
                    v-model="interval"
                    class="w-full"
                >
                    <option
                        v-for="option in billingIntervals"
                        :key="option"
                        :value="option"
                    >
                        {{ t(`plans.interval.${option}`) }}
                    </option>
                </NativeSelect>
            </FormField>
            <p v-else class="text-sm text-ink-muted">
                {{ t(`plans.interval.${draft.billing_interval}`) }}
            </p>

            <FormField
                v-slot="{ control }"
                :label="t('plans.version.effective_from')"
                :hint="t('plans.version.effective_from_hint')"
                :error="errors.effective_from"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="effectiveFrom"
                    type="date"
                    class="w-full"
                />
            </FormField>

            <FormField
                v-if="!draft"
                v-slot="{ control }"
                :label="t('plans.version.copy_from')"
                :error="errors.copy_from"
            >
                <NativeSelect
                    v-bind="control"
                    v-model="copyFrom"
                    class="w-full"
                >
                    <option v-if="copyChoices.length" value="">
                        {{ t('plans.version.copy_latest') }}
                    </option>
                    <option value="template">
                        {{ t('plans.version.copy_template') }}
                    </option>
                    <option
                        v-for="version in copyChoices"
                        :key="version.id"
                        :value="String(version.id)"
                    >
                        {{
                            t('plans.version_no').replace(
                                '{number}',
                                formatNumber(version.version_no, locale),
                            )
                        }}
                    </option>
                </NativeSelect>
            </FormField>

            <div class="grid gap-2">
                <div class="grid gap-4 sm:grid-cols-3">
                    <FormField
                        v-slot="{ control }"
                        :label="t('plans.version.price')"
                        :error="errors.price"
                        :required="!!draft"
                    >
                        <UiInput
                            v-bind="control"
                            v-model="price"
                            type="number"
                            inputmode="decimal"
                            min="0"
                            step="0.01"
                            class="w-full"
                        />
                    </FormField>
                    <FormField
                        v-slot="{ control }"
                        :label="t('plans.version.currency')"
                        :error="errors.currency"
                        :required="!!draft"
                    >
                        <UiInput
                            v-bind="control"
                            v-model="currency"
                            class="w-full uppercase"
                            maxlength="3"
                            autocomplete="off"
                            placeholder="BDT"
                        />
                    </FormField>
                    <FormField
                        v-slot="{ control }"
                        :label="t('plans.version.trial_days')"
                        :error="errors.trial_days"
                    >
                        <UiInput
                            v-bind="control"
                            v-model="trialDays"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            max="365"
                            class="w-full"
                        />
                    </FormField>
                </div>
                <p v-if="!draft" class="text-field-hint text-ink-muted">
                    {{ t('plans.version.copied_hint') }}
                </p>
            </div>

            <fieldset v-if="draft" class="grid gap-2">
                <legend class="mb-1 text-field-label text-ink-muted">
                    {{ t('plans.version.features') }}
                </legend>
                <div
                    v-for="(feature, index) in features"
                    :key="feature.code"
                    class="flex flex-wrap items-center justify-between gap-2"
                >
                    <label class="flex items-center gap-2 text-sm text-ink">
                        <input
                            v-model="enabled"
                            type="checkbox"
                            class="ui-checkbox"
                            :value="feature.code"
                        />
                        {{ textIn(feature.description, locale) }}
                    </label>
                    <FormField
                        v-if="
                            feature.is_limitable &&
                            enabled.includes(feature.code)
                        "
                        v-slot="{ control }"
                        :label="t('plans.version.limit')"
                        :hint="t('plans.version.limit_hint')"
                        :error="errors[`features.${index}.limit`]"
                    >
                        <UiInput
                            v-bind="control"
                            v-model="limits[feature.code]"
                            type="number"
                            inputmode="numeric"
                            min="0"
                            class="w-28"
                        />
                    </FormField>
                </div>
                <p
                    v-if="errors.features"
                    role="alert"
                    class="text-field-hint text-danger"
                >
                    {{ errors.features }}
                </p>
            </fieldset>

            <div class="flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.cancel') }}
                </button>
                <button
                    type="submit"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                >
                    {{ t(draft ? 'module.save' : 'plans.version.open') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
