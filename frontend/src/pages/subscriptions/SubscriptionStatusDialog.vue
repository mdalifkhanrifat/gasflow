<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useStatusCatalogue } from '@/composables/useStatusCatalogue';
import { today } from '../plans/plans';
import {
    movableStatuses,
    type Subscription,
    subscriptionEntity,
    subscriptionTerms,
    subscriptionUrl,
} from './subscriptions';
import { useSubscriptionWrites } from './useSubscriptionWrites';

// Moves a running subscription to a status its current one allows (the
// database's enforced moves, from the status catalogue). Grace needs the day
// it ends; cancelled and expired end the subscription for good.
const emit = defineEmits<{ changed: [subscription: Subscription] }>();
const { t, locale } = useLocale();
const { nextStatuses } = useStatusCatalogue();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const { busy, write } = useSubscriptionWrites((subscription) =>
    emit('changed', subscription),
);
const subscription = ref<Subscription>();
const status = ref('');
const graceEndsAt = ref('');

const options = computed(() =>
    subscription.value
        ? nextStatuses(subscriptionEntity, subscription.value.status).filter(
              (option) =>
                  (movableStatuses as readonly string[]).includes(option.code),
          )
        : [],
);
const ends = computed(() => ['cancelled', 'expired'].includes(status.value));

function tomorrow(): string {
    const day = new Date();
    day.setDate(day.getDate() + 1);
    return day.toLocaleDateString('en-CA');
}

function open(row: Subscription): void {
    subscription.value = row;
    status.value = options.value[0]?.code ?? '';
    graceEndsAt.value = tomorrow();
    clear();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    clear();
    if (!subscription.value || !status.value) {
        return;
    }
    const saved = await write(
        subscriptionUrl(subscription.value, 'status'),
        {
            status: status.value,
            grace_ends_at: status.value === 'grace' ? graceEndsAt.value : null,
        },
        t('subscriptions.status_changed'),
        {
            onInvalid: (error) => {
                fromApi(error);
                void focusFirstError(form.value);
            },
        },
    );
    if (saved) {
        dialog.value?.close();
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="subscription-status-title"
        :title="t('subscriptions.change_status')"
        :description="subscription?.building.name"
    >
        <form
            v-if="subscription"
            ref="form"
            class="grid gap-4"
            novalidate
            @submit.prevent="submit"
        >
            <div class="flex flex-wrap items-center gap-2 text-sm">
                <StatusBadge
                    :entity="subscriptionEntity"
                    :value="subscription.status"
                    compact
                />
                <span class="text-ink-muted">{{
                    subscriptionTerms(subscription, locale, t)
                }}</span>
            </div>
            <p v-if="!options.length" class="text-sm text-ink-muted">
                {{ t('subscriptions.no_next_status') }}
            </p>
            <template v-else>
                <FormField
                    v-slot="{ control }"
                    :label="t('subscriptions.new_status')"
                    :error="errors.status"
                    required
                >
                    <NativeSelect
                        v-bind="control"
                        v-model="status"
                        class="w-full"
                    >
                        <option
                            v-for="option in options"
                            :key="option.code"
                            :value="option.code"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    v-if="status === 'grace'"
                    v-slot="{ control }"
                    :label="t('subscriptions.grace_ends_at')"
                    :hint="t('subscriptions.grace_ends_at_hint')"
                    :error="errors.grace_ends_at"
                    required
                >
                    <UiInput
                        v-bind="control"
                        v-model="graceEndsAt"
                        type="date"
                        :min="today()"
                        class="w-full"
                    />
                </FormField>
                <p v-if="ends" role="note" class="text-field-hint text-danger">
                    {{ t('subscriptions.ends_for_good') }}
                </p>
            </template>
            <div class="flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.cancel') }}
                </button>
                <button
                    v-if="options.length"
                    type="submit"
                    class="ui-button"
                    :class="
                        ends ? 'border-danger text-danger' : 'ui-button-primary'
                    "
                    :disabled="busy || !status"
                >
                    {{ t('subscriptions.change_status') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
