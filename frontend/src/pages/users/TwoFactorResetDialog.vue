<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import { ApiError, writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

// The platform super admin resets the two-step sign-in of a member who lost
// it (D64-3): a written reason, and the super admin's own password when it
// is not recent (423 `password_confirmation_required`).
const emit = defineEmits<{ done: [] }>();
const { t } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi } = useFormErrors();
const dialog = useTemplateRef('dialog');
const target = ref<{ id: string; name: string }>();
const reason = ref('');
const password = ref('');
const needsPassword = ref(false);
const busy = ref(false);

function open(user: { id: string; name: string }): void {
    target.value = user;
    reason.value = '';
    password.value = '';
    needsPassword.value = false;
    clear();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    clear();
    busy.value = true;
    try {
        if (needsPassword.value) {
            await writeJson(
                '/api/v1/auth/user/confirm-password',
                { password: password.value },
                'POST',
            );
            needsPassword.value = false;
        }
        await writeJson(
            `/api/v1/users/${target.value?.id}/two-factor-reset`,
            { reason: reason.value },
            'POST',
        );
        dialog.value?.close();
        notify(t('users.reset_done'));
        emit('done');
    } catch (error) {
        if (
            error instanceof ApiError &&
            error.reason === 'password_confirmation_required'
        ) {
            needsPassword.value = true;
        } else if (!fromApi(error)) {
            notify(t('module.save_failed'), 'danger');
        }
    } finally {
        busy.value = false;
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="two-factor-reset-title"
        :title="t('users.reset_two_factor')"
        :description="
            t('users.reset_description').replace('{name}', target?.name ?? '')
        "
    >
        <form class="grid gap-4" novalidate @submit.prevent="submit">
            <FormField
                v-slot="{ control }"
                :label="t('users.reset_reason')"
                :error="errors.reason"
                required
            >
                <UiInput v-bind="control" v-model="reason" class="w-full" />
            </FormField>
            <FormField
                v-if="needsPassword"
                v-slot="{ control }"
                :label="t('auth.password')"
                :hint="t('two_factor.password_intro')"
                :error="errors.password"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="password"
                    type="password"
                    autocomplete="current-password"
                    class="w-full"
                />
            </FormField>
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
                    class="ui-button border-danger text-danger"
                    :disabled="busy"
                >
                    {{ t('users.reset_two_factor') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
