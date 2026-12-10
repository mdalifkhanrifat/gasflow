<script setup lang="ts">
import { computed, ref, useTemplateRef, watch } from 'vue';
import { readJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { formatMoney, formatNumber } from '@/lib/format';
import {
    type BillingInterval,
    billingIntervals,
    type Plan,
    plansOf,
    textIn,
} from '../plans/plans';
import {
    platformSubscriptionsUrl,
    type Subscription,
    subscriptionTerms,
    subscriptionUrl,
    versionOnSale,
} from './subscriptions';
import { useSubscriptionWrites } from './useSubscriptionWrites';

// Puts a building on a plan (platform.subscription.manage, D77): a plan and
// interval with a version on sale today; its trial unless skipped. For a
// running subscription the same choice changes its plan: the running one is
// cancelled today and the new one starts today, without a trial.
const emit = defineEmits<{ changed: [subscription: Subscription] }>();
const { t, locale } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const { busy, write } = useSubscriptionWrites((subscription) =>
    emit('changed', subscription),
);
const building = ref<{ id: string; name: string }>();
// Set when changing the plan of this running subscription.
const running = ref<Subscription>();
const plans = ref<Plan[]>([]);
const state = ref<'loading' | 'error' | 'ready'>('loading');
const planCode = ref('');
const interval = ref<BillingInterval>('monthly');
const skipTrial = ref(false);

// Plans with something on sale today.
const choices = computed(() =>
    plans.value.filter((plan) =>
        billingIntervals.some((option) => versionOnSale(plan, option)),
    ),
);
const plan = computed(() =>
    choices.value.find((row) => row.code === planCode.value),
);
const intervals = computed(() =>
    billingIntervals.filter(
        (option) => plan.value && versionOnSale(plan.value, option),
    ),
);
const version = computed(() =>
    plan.value ? versionOnSale(plan.value, interval.value) : undefined,
);
const sameVersion = computed(
    () => !!running.value && version.value?.id === running.value.version.id,
);

watch(intervals, (options) => {
    if (options.length && !options.includes(interval.value)) {
        interval.value = options[0]!;
    }
});

async function loadPlans(): Promise<void> {
    state.value = 'loading';
    try {
        plans.value = plansOf(await readJson('/api/v1/plans'));
        state.value = 'ready';
    } catch {
        state.value = 'error';
    }
}

function start(): void {
    clear();
    skipTrial.value = false;
    dialog.value?.open();
    void loadPlans().then(() => {
        const current = running.value;
        planCode.value =
            choices.value.find((row) => row.code === current?.plan.code)
                ?.code ??
            choices.value[0]?.code ??
            '';
        if (current) {
            interval.value = current.version.billing_interval;
        }
    });
}

function subscribe(target: { id: string; name: string }): void {
    building.value = target;
    running.value = undefined;
    start();
}

function changePlan(subscription: Subscription): void {
    building.value = subscription.building;
    running.value = subscription;
    start();
}

async function submit(): Promise<void> {
    clear();
    if (!version.value || !building.value) {
        return;
    }
    const invalid = (error: unknown) => {
        fromApi(error);
        void focusFirstError(form.value);
    };
    const saved = running.value
        ? await write(
              subscriptionUrl(running.value, 'plan-change'),
              { plan_version_id: version.value.id },
              t('subscriptions.plan_changed'),
              { method: 'POST', onInvalid: invalid },
          )
        : await write(
              platformSubscriptionsUrl,
              {
                  building: building.value.id,
                  plan_version_id: version.value.id,
                  skip_trial: skipTrial.value,
              },
              t('subscriptions.subscribed'),
              { method: 'POST', onInvalid: invalid },
          );
    if (saved) {
        dialog.value?.close();
    }
}

defineExpose({ subscribe, changePlan });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="subscribe-title"
        :title="
            t(running ? 'subscriptions.change_plan' : 'subscriptions.subscribe')
        "
        :description="building?.name"
    >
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
            <button type="button" class="ui-button" @click="loadPlans">
                {{ t('module.retry') }}
            </button>
        </StatePanel>
        <StatePanel
            v-else-if="!choices.length"
            state="empty"
            :title="t('subscriptions.nothing_on_sale')"
        />
        <form
            v-else
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <p v-if="running" class="text-sm text-ink-muted">
                {{
                    t('subscriptions.change_plan_from').replace(
                        '{terms}',
                        subscriptionTerms(running, locale, t),
                    )
                }}
            </p>
            <p
                v-if="errors.building || errors.status"
                role="alert"
                class="text-sm text-danger"
            >
                {{ errors.building || errors.status }}
            </p>
            <FormField
                v-slot="{ control }"
                :label="t('subscriptions.plan')"
                :error="errors.plan_version_id"
                required
            >
                <NativeSelect
                    v-bind="control"
                    v-model="planCode"
                    class="w-full"
                >
                    <option
                        v-for="option in choices"
                        :key="option.code"
                        :value="option.code"
                    >
                        {{ textIn(option.name, locale) }}
                    </option>
                </NativeSelect>
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('plans.version.interval')"
                required
            >
                <NativeSelect
                    v-bind="control"
                    v-model="interval"
                    class="w-full"
                >
                    <option
                        v-for="option in intervals"
                        :key="option"
                        :value="option"
                    >
                        {{ t(`plans.interval.${option}`) }}
                    </option>
                </NativeSelect>
            </FormField>
            <p v-if="version" class="text-sm text-ink">
                {{
                    t('plans.version_no').replace(
                        '{number}',
                        formatNumber(version.version_no, locale),
                    )
                }}
                ·
                {{
                    formatMoney(Number(version.price), locale, version.currency)
                }}
            </p>
            <label
                v-if="!running && version && version.trial_days > 0"
                class="flex items-center gap-2 text-sm text-ink"
            >
                <input
                    v-model="skipTrial"
                    type="checkbox"
                    class="ui-checkbox"
                />
                {{
                    t('subscriptions.skip_trial').replace(
                        '{days}',
                        formatNumber(version.trial_days, locale),
                    )
                }}
            </label>
            <p v-if="running" class="text-field-hint text-ink-muted">
                {{ t('subscriptions.change_plan_hint') }}
            </p>
            <p v-if="sameVersion" class="text-field-hint text-ink-muted">
                {{ t('subscriptions.same_version') }}
            </p>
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
                    :disabled="busy || !version || sameVersion"
                >
                    {{
                        t(
                            running
                                ? 'subscriptions.change_plan'
                                : 'subscriptions.subscribe',
                        )
                    }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
