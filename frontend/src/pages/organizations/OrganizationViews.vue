<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';

// The two lists of the page as tabs (links, so the URL keeps the view),
// shown only to someone who may open both.
defineProps<{ current: 'own' | 'directory' }>();
const { t } = useLocale();
const { can } = useCan();
</script>

<template>
    <nav
        v-if="
            can('platform.organization_directory') &&
            (can('organization.view') || can('organization.create'))
        "
        class="detail-tabs"
        :aria-label="t('organizations.views')"
    >
        <RouterLink
            :to="{ name: 'organizations' }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'own' ? 'page' : undefined"
        >
            {{ t('organizations.own_view') }}
        </RouterLink>
        <RouterLink
            :to="{ name: 'organizations', query: { view: 'directory' } }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'directory' ? 'page' : undefined"
        >
            {{ t('organizations.directory_view') }}
        </RouterLink>
    </nav>
</template>
