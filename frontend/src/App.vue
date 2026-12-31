<script setup lang="ts">
import { onErrorCaptured } from 'vue';
import OfflineBanner from '@/components/app/feedback/OfflineBanner.vue';
import ToastRegion from '@/components/app/feedback/ToastRegion.vue';
import { useWorkspace } from '@/composables/useWorkspace';
import ServiceNotice from '@/pages/errors/ServiceNotice.vue';
import router, { navigationFailure } from '@/router';

// A new organization or building loads the page again with its data.
const { contextKey } = useWorkspace();

onErrorCaptured((error) => {
    if (navigationFailure.value) {
        return;
    }

    console.error(error);
    navigationFailure.value = {
        retryHref: router.resolve(router.currentRoute.value.fullPath).href,
        resumeCurrentPage: false,
        offline: false,
    };
    return false;
});
</script>

<template>
    <ServiceNotice
        v-if="navigationFailure"
        :mode="navigationFailure.offline ? 'offline' : 'error'"
        :retry-href="navigationFailure.retryHref"
        :resume-current-page="navigationFailure.resumeCurrentPage"
        @resume="navigationFailure = undefined"
    />
    <RouterView v-else v-slot="{ Component }">
        <component :is="Component" :key="contextKey" />
    </RouterView>
    <OfflineBanner />
    <ToastRegion />
</template>
