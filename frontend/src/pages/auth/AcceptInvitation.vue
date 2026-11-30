<script setup lang="ts">
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ApiError, readJson, writeJson } from '@/api/client';
import BrandLogo from '@/components/app/BrandLogo.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { loadCurrentUser } from '@/composables/useAuth';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';

interface Invitation {
    organization: { id: string; name: string };
    email: string;
    name: string;
    new_user: boolean;
    signed_in_as_invitee: boolean;
}

// The page an invitation email opens (D64-1): the API answers the same path
// tail and query (a signed link, seven days). A new person chooses a name
// and a password; an existing user signs in first, then accepts.
const { t } = useLocale();
const route = useRoute();
const router = useRouter();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const invitation = ref<Invitation>();
const state = ref<'loading' | 'ready' | 'expired' | 'closed' | 'error'>(
    'loading',
);
const name = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const busy = ref(false);

const apiPath = computed(
    () =>
        `/api/v1/invitations/${String(route.params.membership)}` +
        location.search,
);

watchEffect(() => {
    document.title = t('invitation.title') + ' - GasFlow';
});

function stateOf(error: unknown): 'expired' | 'closed' | 'error' {
    if (error instanceof ApiError && error.status === 403) {
        return 'expired';
    }
    return error instanceof ApiError && error.status === 404
        ? 'closed'
        : 'error';
}

async function load(): Promise<void> {
    state.value = 'loading';
    try {
        const payload = (await readJson(apiPath.value)) as {
            data: Invitation;
        };
        invitation.value = payload.data;
        name.value = payload.data.name;
        state.value = 'ready';
    } catch (error) {
        state.value = stateOf(error);
    }
}

async function accept(): Promise<void> {
    clear();
    busy.value = true;
    try {
        await writeJson(
            apiPath.value,
            invitation.value?.new_user
                ? {
                      name: name.value,
                      password: password.value,
                      password_confirmation: passwordConfirmation.value,
                  }
                : {},
        );
        await loadCurrentUser();
        await router.replace({ name: 'platform-dashboard' });
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            state.value = stateOf(error);
        }
    } finally {
        busy.value = false;
    }
}

onMounted(load);
</script>

<template>
    <PublicLayout>
        <main class="public-stage grid grow place-items-center px-4 py-12">
            <section
                class="w-full max-w-sm rounded-panel border border-line bg-surface p-5 shadow-panel sm:p-7"
            >
                <BrandLogo class="mb-2 text-ink" />
                <h1 class="mt-1 text-page-title font-bold text-ink">
                    {{ t('invitation.title') }}
                </h1>
                <StatePanel
                    v-if="state === 'loading'"
                    class="mt-4"
                    state="loading"
                    :title="t('module.loading')"
                />
                <StatePanel
                    v-else-if="state !== 'ready'"
                    class="mt-4"
                    state="error"
                    :title="t(`invitation.${state}`)"
                    :description="t('invitation.ask_again')"
                />
                <template v-else-if="invitation">
                    <p class="mt-2 text-sm text-ink-muted">
                        {{
                            t('invitation.intro').replace(
                                '{organization}',
                                invitation.organization.name,
                            )
                        }}
                    </p>
                    <p class="mt-1 text-sm font-semibold break-all text-ink">
                        {{ invitation.email }}
                    </p>

                    <form
                        v-if="invitation.new_user"
                        ref="form"
                        class="mt-5 grid gap-4"
                        novalidate
                        @submit.prevent="accept"
                    >
                        <FormField
                            v-slot="{ control }"
                            :label="t('invitation.name')"
                            :error="errors.name"
                            required
                        >
                            <UiInput
                                v-bind="control"
                                v-model="name"
                                autocomplete="name"
                                class="w-full"
                            />
                        </FormField>
                        <FormField
                            v-slot="{ control }"
                            :label="t('invitation.password')"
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
                        <button
                            type="submit"
                            class="ui-button ui-button-primary justify-center"
                            :disabled="busy"
                        >
                            {{ t('invitation.accept') }}
                        </button>
                    </form>
                    <div
                        v-else-if="invitation.signed_in_as_invitee"
                        class="mt-5"
                    >
                        <button
                            type="button"
                            class="ui-button ui-button-primary w-full justify-center"
                            :disabled="busy"
                            @click="accept"
                        >
                            {{ t('invitation.accept') }}
                        </button>
                    </div>
                    <div v-else class="mt-5 grid gap-3">
                        <p class="text-sm text-ink">
                            {{ t('invitation.sign_in_first') }}
                        </p>
                        <RouterLink
                            :to="{
                                name: 'sign-in',
                                query: { redirect: route.fullPath },
                            }"
                            class="ui-button ui-button-primary justify-center"
                        >
                            {{ t('auth.sign_in') }}
                        </RouterLink>
                    </div>
                </template>
            </section>
        </main>
    </PublicLayout>
</template>
