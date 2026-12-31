<script setup lang="ts">
import { computed, watchEffect } from 'vue';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import NoticeSwitch from '@/components/app/NoticeSwitch.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import ThemeSwitcher from '@/components/app/navigation/ThemeSwitcher.vue';
import { useAuth } from '@/composables/useAuth';
import { useLocale } from '@/composables/useLocale';
import { useWorkspace } from '@/composables/useWorkspace';
import AppShell from '@/layouts/AppShell.vue';
import { initialsOf } from '@/lib/format';
import { roleLabel } from '@/lib/roles';
import PasswordPanel from './PasswordPanel.vue';
import SessionsPanel from './SessionsPanel.vue';
import TwoFactorPanel from './TwoFactorPanel.vue';

// The signed-in user's own account: who they are, their password, two-step
// sign-in, where they are signed in, and how GasFlow looks here.
const { t } = useLocale();
const { currentUser } = useAuth();
const { organization } = useWorkspace();
const platformRoles = computed(() =>
    (currentUser.value?.platform_roles ?? [])
        .map((code) => roleLabel(t, code))
        .join(', '),
);

watchEffect(() => {
    document.title = t('profile.title') + ' - GasFlow';
});
</script>

<template>
    <AppShell :page-label="t('profile.title')">
        <div class="grid gap-4">
            <PageHeading
                :title="t('profile.title')"
                :description="t('profile.description')"
            />
            <div
                class="grid min-w-0 items-start gap-3.5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.45fr)]"
            >
                <div class="grid min-w-0 gap-3.5">
                    <DashboardPanel :title="t('profile.account_title')">
                        <div class="px-4 pb-5">
                            <div
                                class="flex items-center gap-3 border-b border-line pb-4"
                            >
                                <span
                                    class="grid size-12 shrink-0 place-items-center rounded-full bg-nav-avatar font-bold text-nav-avatar-ink"
                                    aria-hidden="true"
                                    >{{
                                        initialsOf(currentUser?.user.name)
                                    }}</span
                                >
                                <div class="min-w-0">
                                    <p
                                        class="truncate text-sm font-semibold text-ink"
                                    >
                                        {{ currentUser?.user.name }}
                                    </p>
                                    <p class="truncate text-xs text-ink-muted">
                                        {{ currentUser?.user.email }}
                                    </p>
                                </div>
                            </div>
                            <dl class="mt-4 grid gap-3">
                                <div>
                                    <dt class="text-field-label text-ink-muted">
                                        {{ t('topbar.organization') }}
                                    </dt>
                                    <dd
                                        class="mt-1 text-field-output font-medium text-ink"
                                    >
                                        {{ organization?.name ?? '—' }}
                                    </dd>
                                </div>
                                <div v-if="platformRoles">
                                    <dt class="text-field-label text-ink-muted">
                                        {{ t('profile.platform_roles') }}
                                    </dt>
                                    <dd
                                        class="mt-1 text-field-output font-medium text-ink"
                                    >
                                        {{ platformRoles }}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    </DashboardPanel>
                    <PasswordPanel />
                    <DashboardPanel
                        v-if="currentUser?.takes_readings"
                        :title="t('notices.title')"
                        :subtitle="t('notices.detail')"
                    >
                        <NoticeSwitch full class="px-4 pb-4" />
                    </DashboardPanel>
                    <DashboardPanel
                        :title="t('profile.appearance')"
                        :subtitle="t('profile.appearance_detail')"
                    >
                        <div class="max-w-xs px-4 pb-4"><ThemeSwitcher /></div>
                    </DashboardPanel>
                </div>
                <div class="grid min-w-0 gap-3.5">
                    <TwoFactorPanel />
                    <SessionsPanel />
                </div>
            </div>
        </div>
    </AppShell>
</template>
