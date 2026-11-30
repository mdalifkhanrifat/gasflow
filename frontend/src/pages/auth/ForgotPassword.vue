<script setup lang="ts">
import { ref, useTemplateRef, watchEffect } from 'vue';
import { writeJson } from '@/api/client';
import BrandLogo from '@/components/app/BrandLogo.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';

// Asks for a reset link (Fortify): the answer is the same for every email,
// so the page says the same too.
const { t } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const email = ref('');
const sent = ref(false);
const failed = ref(false);
const busy = ref(false);

watchEffect(() => {
    document.title = t('password.forgot_title') + ' - GasFlow';
});

async function submit(): Promise<void> {
    clear();
    failed.value = false;
    busy.value = true;
    try {
        await writeJson(
            '/api/v1/auth/forgot-password',
            { email: email.value },
            'POST',
        );
        sent.value = true;
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            failed.value = true;
        }
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <PublicLayout>
        <main class="public-stage grid grow place-items-center px-4 py-12">
            <section
                class="w-full max-w-sm rounded-panel border border-line bg-surface p-5 shadow-panel sm:p-7"
            >
                <BrandLogo class="mb-2 text-ink" />
                <h1 class="mt-1 text-page-title font-bold text-ink">
                    {{ t('password.forgot_title') }}
                </h1>
                <p v-if="sent" role="status" class="mt-3 text-sm text-ink">
                    {{ t('password.link_sent') }}
                </p>
                <form
                    v-else
                    ref="form"
                    class="mt-5 grid gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <p class="text-sm text-ink-muted">
                        {{ t('password.forgot_description') }}
                    </p>
                    <FormField
                        v-slot="{ control }"
                        :label="t('auth.email')"
                        :error="errors.email"
                        required
                    >
                        <UiInput
                            v-bind="control"
                            v-model="email"
                            type="email"
                            autocomplete="username"
                            class="w-full"
                        />
                    </FormField>
                    <p
                        v-if="failed"
                        role="alert"
                        class="text-field-hint text-danger"
                    >
                        {{ t('auth.failed') }}
                    </p>
                    <button
                        type="submit"
                        class="ui-button ui-button-primary justify-center"
                        :disabled="busy"
                    >
                        {{ t('password.send_link') }}
                    </button>
                </form>
                <p class="mt-5 border-t border-line pt-4 text-xs">
                    <RouterLink
                        :to="{ name: 'sign-in' }"
                        class="font-semibold text-primary underline-offset-2 hover:underline"
                        >{{ t('password.back_to_sign_in') }}</RouterLink
                    >
                </p>
            </section>
        </main>
    </PublicLayout>
</template>
