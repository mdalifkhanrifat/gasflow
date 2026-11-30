<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import { writeJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

// The user's own password: the current one, then the new one twice.
const { t } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const current = ref('');
const next = ref('');
const confirmation = ref('');
const busy = ref(false);

async function submit(): Promise<void> {
    clear();
    busy.value = true;
    try {
        await writeJson('/api/v1/auth/user/password', {
            current_password: current.value,
            password: next.value,
            password_confirmation: confirmation.value,
        });
        current.value = next.value = confirmation.value = '';
        notify(t('profile.password_changed'));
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
</script>

<template>
    <DashboardPanel :title="t('profile.password_title')">
        <form
            ref="form"
            class="grid gap-4 px-4 pb-4"
            novalidate
            @submit.prevent="submit"
        >
            <FormField
                v-slot="{ control }"
                :label="t('profile.current_password')"
                :error="errors.current_password"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="current"
                    type="password"
                    autocomplete="current-password"
                    class="w-full"
                />
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('password.new')"
                :error="errors.password"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="next"
                    type="password"
                    autocomplete="new-password"
                    class="w-full"
                />
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('invitation.password_confirmation')"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="confirmation"
                    type="password"
                    autocomplete="new-password"
                    class="w-full"
                />
            </FormField>
            <div>
                <button
                    type="submit"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                >
                    {{ t('password.save') }}
                </button>
            </div>
        </form>
    </DashboardPanel>
</template>
