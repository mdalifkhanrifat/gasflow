<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useCan } from '@/composables/useCan';
import DirectoryListing from './DirectoryListing.vue';
import OrganizationsListing from './OrganizationsListing.vue';

// Organizations: the user's own organizations and, for platform staff with
// platform.organization_directory, every organization on the platform
// (D73-4). One list at a time; ?view=directory shows the second.
const route = useRoute();
const { can } = useCan();
const view = computed(() =>
    can('platform.organization_directory') &&
    (route.query.view === 'directory' ||
        !(can('organization.view') || can('organization.create')))
        ? 'directory'
        : 'own',
);
</script>

<template>
    <DirectoryListing v-if="view === 'directory'" />
    <OrganizationsListing v-else />
</template>
