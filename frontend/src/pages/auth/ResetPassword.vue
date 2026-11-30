<script setup lang="ts">
import { ref, useTemplateRef, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { writeJson } from '@/api/client';
import BrandLogo from '@/components/app/BrandLogo.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import PublicLayout from '@/layouts/PublicLayout.vue';

// The page a reset email opens (/reset-password/{token}?email=…): a new
// password, then the sign-in page.
const { t } = useLocale();
const { notify } = useToast();
const route = useRoute();
const router = useRouter();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const email = ref(
    typeof route.query.email === 'string' ? route.query.email : '',
);
const password = ref('');
const passwordConfirmation = ref('');
const failed = ref(false);
const busy = ref(false);

watchEffect(() => {
    document.title = t('password.reset_title') + ' - GasFlow';
});

async function submit(): Promise<void> {
    clear();
    failed.value = false;
    busy.value = true;
    try {
        await writeJson(
            '/api/v1/auth/reset-password',
            {
                token: String(route.params.token),
                email: email.value,
                password: password.value,
                password_confirmation: passwordConfirmation.value,
            },
            'POST',
        );
        notify(t('password.reset_done'));
        await router.replace({ name: 'sign-in' });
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
                    {{ t('password.reset_title') }}
                </h1>
                <form
                    ref="form"
                    class="mt-5 grid gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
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
                    <FormField
                        v-slot="{ control }"
                        :label="t('password.new')"
                        :error="errors.password"
                        required
                    >
                        <UiInput
                            v-bind="control"
                            v-model="password"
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
                            v-model="passwordConfirmation"
                            type="password"
                            autocomplete="new-password"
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
                        {{ t('password.save') }}
                    </button>
                </form>
            </section>
        </main>
    </PublicLayout>
</template>
