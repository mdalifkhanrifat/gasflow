<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ApiError } from '@/api/client';
import BrandLogo from '@/components/app/BrandLogo.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useAuth } from '@/composables/useAuth';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';

const { t } = useLocale();
const { signIn, passTwoFactorChallenge } = useAuth();
const route = useRoute();
const router = useRouter();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');

const step = ref<'password' | 'two-factor'>('password');
const useRecoveryCode = ref(false);
const email = ref('');
const password = ref('');
const remember = ref(false);
const code = ref('');
const passwordVisible = ref(false);
const busy = ref(false);
const failure = ref('');

const title = computed(() =>
    t(step.value === 'password' ? 'auth.sign_in' : 'auth.two_factor_title'),
);

watchEffect(() => {
    document.title = title.value + ' - GasFlow';
});

function messageOf(error: unknown): string {
    if (
        error instanceof ApiError &&
        typeof error.payload === 'object' &&
        error.payload !== null &&
        'message' in error.payload &&
        typeof error.payload.message === 'string' &&
        error.status === 429
    ) {
        return error.payload.message;
    }
    return t('auth.failed');
}

async function continueToApp(): Promise<void> {
    const target = route.query.redirect;
    await router.replace(
        typeof target === 'string' &&
            target.startsWith('/') &&
            !target.startsWith('//')
            ? target
            : { name: 'platform-dashboard' },
    );
}

async function submit(): Promise<void> {
    clear();
    failure.value = '';
    busy.value = true;
    try {
        if (step.value === 'password') {
            const result = await signIn(
                email.value,
                password.value,
                remember.value,
            );
            password.value = '';
            if (result === 'two-factor') {
                step.value = 'two-factor';
                await nextTick();
                form.value?.querySelector<HTMLInputElement>('input')?.focus();
                return;
            }
        } else {
            await passTwoFactorChallenge(
                useRecoveryCode.value
                    ? { recovery_code: code.value.trim() }
                    : { code: code.value.replace(/\s/g, '') },
            );
        }
        await continueToApp();
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            failure.value = messageOf(error);
        }
    } finally {
        busy.value = false;
    }
}

async function switchCodeKind(): Promise<void> {
    useRecoveryCode.value = !useRecoveryCode.value;
    code.value = '';
    clear();
    await nextTick();
    form.value?.querySelector<HTMLInputElement>('input')?.focus();
}

function startOver(): void {
    step.value = 'password';
    useRecoveryCode.value = false;
    code.value = '';
    clear();
    failure.value = '';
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
                    {{ title }}
                </h1>
                <p class="mt-2 text-sm text-ink-muted">
                    {{
                        step === 'password'
                            ? t('auth.description')
                            : t(
                                  useRecoveryCode
                                      ? 'auth.recovery_code_description'
                                      : 'auth.two_factor_description',
                              )
                    }}
                </p>

                <form
                    ref="form"
                    class="mt-5 grid gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <template v-if="step === 'password'">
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
                            :label="t('auth.password')"
                            :error="errors.password"
                            required
                        >
                            <div class="relative">
                                <UiInput
                                    v-bind="control"
                                    v-model="password"
                                    :type="
                                        passwordVisible ? 'text' : 'password'
                                    "
                                    autocomplete="current-password"
                                    class="w-full pe-18"
                                />
                                <button
                                    type="button"
                                    class="absolute inset-y-0 end-0 rounded-control px-2.5 text-xs font-semibold text-primary focus-visible:outline-2 focus-visible:outline-focus"
                                    :aria-pressed="passwordVisible"
                                    :aria-controls="control.id"
                                    @click="passwordVisible = !passwordVisible"
                                >
                                    {{
                                        t(
                                            passwordVisible
                                                ? 'auth.hide'
                                                : 'auth.show',
                                        )
                                    }}
                                </button>
                            </div>
                        </FormField>
                        <div
                            class="flex flex-wrap items-center justify-between gap-2"
                        >
                            <label
                                class="flex items-center gap-2 text-sm text-ink"
                            >
                                <input
                                    v-model="remember"
                                    type="checkbox"
                                    class="ui-checkbox"
                                />
                                {{ t('auth.remember') }}
                            </label>
                            <RouterLink
                                :to="{ name: 'forgot-password' }"
                                class="text-xs font-semibold text-primary underline-offset-2 hover:underline"
                                >{{ t('password.forgot_link') }}</RouterLink
                            >
                        </div>
                    </template>
                    <template v-else>
                        <FormField
                            v-slot="{ control }"
                            :label="
                                t(
                                    useRecoveryCode
                                        ? 'auth.recovery_code'
                                        : 'auth.code',
                                )
                            "
                            :error="
                                useRecoveryCode
                                    ? errors.recovery_code
                                    : errors.code
                            "
                            required
                        >
                            <UiInput
                                v-bind="control"
                                v-model="code"
                                :inputmode="
                                    useRecoveryCode ? 'text' : 'numeric'
                                "
                                :autocomplete="
                                    useRecoveryCode ? 'off' : 'one-time-code'
                                "
                                class="w-full"
                            />
                        </FormField>
                    </template>

                    <p
                        v-if="failure"
                        role="alert"
                        class="text-field-hint text-danger"
                    >
                        {{ failure }}
                    </p>

                    <button
                        type="submit"
                        class="ui-button ui-button-primary justify-center"
                        :disabled="busy"
                    >
                        {{
                            t(
                                step === 'password'
                                    ? 'auth.sign_in'
                                    : 'auth.verify',
                            )
                        }}
                    </button>

                    <div
                        v-if="step === 'two-factor'"
                        class="flex flex-wrap justify-between gap-2 text-xs"
                    >
                        <button
                            type="button"
                            class="font-semibold text-primary underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-focus"
                            @click="switchCodeKind"
                        >
                            {{
                                t(
                                    useRecoveryCode
                                        ? 'auth.use_code'
                                        : 'auth.use_recovery_code',
                                )
                            }}
                        </button>
                        <button
                            type="button"
                            class="font-semibold text-ink-muted underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-focus"
                            @click="startOver"
                        >
                            {{ t('auth.start_over') }}
                        </button>
                    </div>
                </form>

                <p
                    class="mt-5 border-t border-line pt-4 text-xs text-ink-muted"
                >
                    {{ t('auth.need_access') }}
                    <RouterLink
                        :to="{ name: 'public-landing', hash: '#setup' }"
                        class="font-semibold text-primary underline-offset-2 hover:underline"
                        >{{ t('public.setup_link') }}</RouterLink
                    >
                </p>
                <p class="mt-2 text-xs text-ink-muted">
                    {{ t('my_bills.customer') }}
                    <RouterLink
                        :to="{ name: 'customer-bills' }"
                        class="font-semibold text-primary underline-offset-2 hover:underline"
                        >{{ t('my_bills.title') }}</RouterLink
                    >
                </p>
            </section>
        </main>
    </PublicLayout>
</template>
