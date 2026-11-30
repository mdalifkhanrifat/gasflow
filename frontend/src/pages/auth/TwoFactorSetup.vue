<script setup lang="ts">
import { watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import BrandLogo from '@/components/app/BrandLogo.vue';
import TwoFactorEnrolment from '@/components/app/auth/TwoFactorEnrolment.vue';
import { useAuth } from '@/composables/useAuth';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';

// A user whose role requires two-factor sign-in (D63) reaches only this page
// until it is on; then they go on to the page they asked for.
const { t } = useLocale();
const { loadCurrentUser, signOut } = useAuth();
const route = useRoute();
const router = useRouter();

watchEffect(() => {
    document.title = t('two_factor.setup_title') + ' - GasFlow';
});

async function finish(): Promise<void> {
    await loadCurrentUser();
    const target = route.query.redirect;
    await router.replace(
        typeof target === 'string' &&
            target.startsWith('/') &&
            !target.startsWith('//')
            ? target
            : { name: 'platform-dashboard' },
    );
}

async function leave(): Promise<void> {
    await signOut().catch(() => undefined);
    await router.push({ name: 'sign-in' });
}
</script>

<template>
    <PublicLayout>
        <main class="public-stage grid grow place-items-center px-4 py-12">
            <section
                class="w-full max-w-md rounded-panel border border-line bg-surface p-5 shadow-panel sm:p-7"
            >
                <BrandLogo class="mb-2 text-ink" />
                <h1 class="mt-1 text-page-title font-bold text-ink">
                    {{ t('two_factor.setup_title') }}
                </h1>
                <p class="mt-2 mb-5 text-sm text-ink-muted">
                    {{ t('two_factor.setup_required') }}
                </p>
                <TwoFactorEnrolment @done="finish" />
                <p
                    class="mt-5 border-t border-line pt-4 text-xs text-ink-muted"
                >
                    <button
                        type="button"
                        class="font-semibold text-primary underline-offset-2 hover:underline focus-visible:outline-2 focus-visible:outline-focus"
                        @click="leave"
                    >
                        {{ t('auth.sign_out') }}
                    </button>
                </p>
            </section>
        </main>
    </PublicLayout>
</template>
