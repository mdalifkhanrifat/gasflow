<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import { type Gateway, gatewaysUrl } from './gateways';

// The account with one provider. Saved secrets are not shown: an empty field
// keeps the one there is, unless the account becomes another.
const props = defineProps<{ gateway: Gateway }>();
const { t } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const shown = ref(props.gateway);
const identifier = ref('');
const active = ref(false);
const secrets = ref<Record<string, string>>({});

function show(next: Gateway): void {
    shown.value = next;
    identifier.value = next.identifier ?? '';
    active.value = next.active;
    secrets.value = Object.fromEntries(next.secrets.map((name) => [name, '']));
}
show(props.gateway);

const keeps = computed(
    () =>
        shown.value.saved && identifier.value.trim() === shown.value.identifier,
);
const { busy, write } = useRecordWrite(
    (payload) => (payload as { data: Gateway }).data,
    show,
);

async function submit(): Promise<void> {
    clear();
    await write(
        `${gatewaysUrl}/${shown.value.provider}`,
        {
            identifier: identifier.value,
            active: active.value,
            secrets: secrets.value,
        },
        t('module.saved'),
        {
            onInvalid: (error) => {
                fromApi(error);
                void focusFirstError(form.value);
            },
        },
    );
}
</script>

<template>
    <DashboardPanel :title="shown.name">
        <template #action>
            <UiBadge :tone="shown.active ? 'success' : 'neutral'">
                {{
                    t(
                        shown.active
                            ? 'gateway.on'
                            : shown.saved
                              ? 'gateway.off'
                              : 'gateway.none',
                    )
                }}
            </UiBadge>
        </template>
        <form
            ref="form"
            class="px-4 pb-4"
            novalidate
            autocomplete="off"
            @submit.prevent="submit"
        >
            <fieldset class="grid min-w-0 gap-4" :disabled="busy">
                <FormField
                    v-slot="{ control }"
                    :label="t(`gateway.identifier.${shown.provider}`)"
                    :error="errors.identifier"
                    required
                >
                    <UiInput
                        v-bind="control"
                        v-model="identifier"
                        name="identifier"
                        maxlength="100"
                        autocomplete="off"
                    />
                </FormField>
                <FormField
                    v-for="name in shown.secrets"
                    :key="name"
                    v-slot="{ control }"
                    :label="t(`gateway.secret.${name}`)"
                    :hint="keeps ? t('gateway.kept') : undefined"
                    :error="errors[`secrets.${name}`]"
                    :required="!keeps"
                >
                    <UiInput
                        v-bind="control"
                        v-model="secrets[name]"
                        :name="name"
                        type="password"
                        maxlength="500"
                        autocomplete="new-password"
                    />
                </FormField>
                <label class="inline-flex min-h-8 items-center gap-2 text-sm">
                    <input
                        v-model="active"
                        type="checkbox"
                        name="active"
                        class="ui-checkbox"
                    />
                    {{ t('gateway.use') }}
                </label>
                <div>
                    <button type="submit" class="ui-button ui-button-primary">
                        {{ t('module.save') }}
                    </button>
                </div>
            </fieldset>
        </form>
    </DashboardPanel>
</template>
