<script setup lang="ts">
import { computed, ref, useTemplateRef } from 'vue';
import { ApiError, writeJson } from '@/api/client';
import TwoFactorEnrolment from '@/components/app/auth/TwoFactorEnrolment.vue';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { loadCurrentUser, useAuth } from '@/composables/useAuth';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

// Two-step sign-in on the Profile page: turn it on (or a new secret), new
// recovery codes, and turn it off where the role allows. A setting that
// needs a recent password asks for it first (423
// `password_confirmation_required`), then runs again.
const { t } = useLocale();
const { notify } = useToast();
const { currentUser } = useAuth();
const { errors, clear, fromApi } = useFormErrors();
const passwordDialog = useTemplateRef('passwordDialog');
const mode = ref<'idle' | 'enrol' | 'renew'>('idle');
const password = ref('');
const busy = ref(false);
let pending: (() => Promise<void>) | undefined;

const user = computed(() => currentUser.value?.user);

async function withRecentPassword(action: () => Promise<void>): Promise<void> {
    try {
        await action();
    } catch (error) {
        if (
            error instanceof ApiError &&
            error.reason === 'password_confirmation_required'
        ) {
            pending = action;
            password.value = '';
            clear();
            passwordDialog.value?.open();
            return;
        }
        notify(t('module.save_failed'), 'danger');
    }
}

async function confirmPassword(): Promise<void> {
    busy.value = true;
    clear();
    try {
        await writeJson(
            '/api/v1/auth/user/confirm-password',
            { password: password.value },
            'POST',
        );
        passwordDialog.value?.close();
        const action = pending;
        pending = undefined;
        await action?.();
    } catch (error) {
        if (!fromApi(error)) {
            notify(t('module.save_failed'), 'danger');
        }
    } finally {
        busy.value = false;
    }
}

async function finished(): Promise<void> {
    mode.value = 'idle';
    await loadCurrentUser();
    notify(t('profile.two_factor_saved'));
}

function turnOff(): Promise<void> {
    return withRecentPassword(async () => {
        await writeJson(
            '/api/v1/auth/user/two-factor-authentication',
            {},
            'DELETE',
        );
        await loadCurrentUser();
        notify(t('profile.two_factor_off'));
    });
}
</script>

<template>
    <DashboardPanel
        :title="t('profile.two_factor_title')"
        :subtitle="t('profile.two_factor_detail')"
    >
        <template #action>
            <UiBadge :tone="user?.mfa_enabled ? 'success' : 'neutral'">
                {{
                    t(
                        user?.mfa_enabled
                            ? 'profile.two_factor_on_badge'
                            : 'profile.two_factor_off_badge',
                    )
                }}
            </UiBadge>
        </template>
        <div class="grid gap-3 px-4 pb-4">
            <TwoFactorEnrolment
                v-if="mode !== 'idle'"
                :renew="mode === 'renew'"
                @done="finished"
            />
            <template v-else>
                <p v-if="user?.mfa_enabled" class="text-sm text-ink-muted">
                    {{
                        t('profile.recovery_left').replace(
                            '{count}',
                            String(user.recovery_codes_left ?? 0),
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="!user?.mfa_enabled"
                        type="button"
                        class="ui-button ui-button-primary"
                        @click="mode = 'enrol'"
                    >
                        {{ t('profile.two_factor_turn_on') }}
                    </button>
                    <template v-else>
                        <button
                            type="button"
                            class="ui-button"
                            @click="mode = 'renew'"
                        >
                            {{ t('profile.two_factor_new_secret') }}
                        </button>
                        <button
                            v-if="!user.mfa_required"
                            type="button"
                            class="ui-button border-danger text-danger"
                            @click="turnOff"
                        >
                            {{ t('profile.two_factor_turn_off') }}
                        </button>
                    </template>
                </div>
                <p v-if="user?.mfa_required" class="text-xs text-ink-muted">
                    {{ t('profile.two_factor_required_note') }}
                </p>
            </template>
        </div>
    </DashboardPanel>
    <FormDialog
        ref="passwordDialog"
        title-id="profile-password-title"
        :title="t('two_factor.password_intro')"
    >
        <form class="grid gap-4" novalidate @submit.prevent="confirmPassword">
            <FormField
                v-slot="{ control }"
                :label="t('auth.password')"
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
                    @click="passwordDialog?.close()"
                >
                    {{ t('module.cancel') }}
                </button>
                <button
                    type="submit"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                >
                    {{ t('two_factor.continue') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
