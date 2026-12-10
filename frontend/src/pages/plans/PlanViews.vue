<script setup lang="ts">
import { RouterLink } from 'vue-router';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';

// Plans and the building subscriptions to them as tabs (links, so the URL
// keeps the view), shown only to someone who may read subscriptions.
defineProps<{ current: 'plans' | 'subscriptions' }>();
const { t } = useLocale();
const { can } = useCan();
</script>

<template>
    <nav
        v-if="can(['platform.subscription.view', 'subscription.view'])"
        class="detail-tabs"
        :aria-label="t('navigation.plans')"
    >
        <RouterLink
            :to="{ name: 'plans' }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'plans' ? 'page' : undefined"
        >
            {{ t('plans.title') }}
        </RouterLink>
        <RouterLink
            :to="{ name: 'subscriptions' }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'subscriptions' ? 'page' : undefined"
        >
            {{ t('subscriptions.title') }}
        </RouterLink>
    </nav>
</template>
