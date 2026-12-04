<script setup lang="ts">
import { Building2 } from '@lucide/vue';
import { ref, watchEffect } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';
import AppShell from '@/layouts/AppShell.vue';

// A member of several organizations who has not chosen one yet lands here
// instead of a 403 (D71-4): choosing one goes on to the page they asked for.
const { t } = useLocale();
const { notify } = useToast();
const { organizations, chooseOrganization } = useWorkspace();
const route = useRoute();
const router = useRouter();
const busy = ref(false);

const types = [
    'gas_vendor',
    'building_owner',
    'management',
    'operator',
    'other',
] as const;

watchEffect(() => {
    document.title = t('workspace.choose_organization') + ' - GasFlow';
});

async function choose(id: string): Promise<void> {
    busy.value = true;
    try {
        await chooseOrganization(id);
        const target = route.query.redirect;
        await router.replace(
            typeof target === 'string' &&
                target.startsWith('/') &&
                !target.startsWith('//')
                ? target
                : { name: 'platform-dashboard' },
        );
    } catch {
        notify(t('workspace.change_failed'), 'danger');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <AppShell :page-label="t('workspace.choose_organization')">
        <div class="grid max-w-2xl gap-4">
            <PageHeading
                :title="t('workspace.choose_organization')"
                :description="t('workspace.choose_description')"
            />
            <DashboardPanel :title="t('workspace.your_organizations')">
                <ul class="grid gap-2 px-4 pb-4">
                    <li v-for="option in organizations" :key="option.id">
                        <button
                            type="button"
                            class="ui-button w-full justify-start gap-3 text-start"
                            :disabled="busy"
                            @click="choose(option.id)"
                        >
                            <Building2 aria-hidden="true" />
                            <span class="min-w-0 grow truncate font-semibold">
                                {{ option.name }}
                            </span>
                            <span class="text-xs text-ink-muted">
                                {{
                                    t(
                                        `organizations.type.${option.organization_type as (typeof types)[number]}`,
                                    )
                                }}
                            </span>
                        </button>
                    </li>
                </ul>
            </DashboardPanel>
        </div>
    </AppShell>
</template>
