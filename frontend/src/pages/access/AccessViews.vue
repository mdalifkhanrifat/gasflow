<script setup lang="ts">
import { Copy } from '@lucide/vue';
import { RouterLink } from 'vue-router';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';

// The two lists of the page as tabs (links, so the URL keeps the view),
// and on the grants list the organization's own ID: another organization
// needs it to grant access to this one.
defineProps<{ current: 'grants' | 'people' }>();
const { t } = useLocale();
const { can } = useCan();
const { notify } = useToast();
const { organization } = useWorkspace();

async function copyId(): Promise<void> {
    try {
        await navigator.clipboard.writeText(organization.value?.id ?? '');
        notify(t('access.id_copied'));
    } catch {
        notify(t('module.save_failed'), 'danger');
    }
}
</script>

<template>
    <div class="flex flex-wrap items-end justify-between gap-3">
        <nav
            v-if="
                can('building_access.view') && can('building_membership.view')
            "
            class="detail-tabs"
            :aria-label="t('access.views')"
        >
            <RouterLink
                :to="{ name: 'access' }"
                class="detail-tab inline-flex items-center"
                :aria-current="current === 'grants' ? 'page' : undefined"
            >
                {{ t('access.grants_view') }}
            </RouterLink>
            <RouterLink
                :to="{ name: 'access', query: { view: 'people' } }"
                class="detail-tab inline-flex items-center"
                :aria-current="current === 'people' ? 'page' : undefined"
            >
                {{ t('access.people_view') }}
            </RouterLink>
        </nav>
        <p
            v-if="current === 'grants' && organization"
            class="flex flex-wrap items-center gap-2 text-sm text-ink-muted"
        >
            {{ t('access.own_id') }}
            <code class="font-mono text-ink">{{ organization.id }}</code>
            <button
                type="button"
                class="table-action"
                :title="t('access.copy_id')"
                :aria-label="t('access.copy_id')"
                @click="copyId"
            >
                <Copy />
            </button>
        </p>
    </div>
</template>
