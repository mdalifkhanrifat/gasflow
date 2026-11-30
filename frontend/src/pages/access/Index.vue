<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import { useCan } from '@/composables/useCan';
import GrantsListing from './GrantsListing.vue';
import PeopleListing from './PeopleListing.vue';

// Tenancy & Building Access: the access grants the organization gave (its
// buildings) or received, and where its own people work. One list at a
// time; ?view=people shows the second.
const route = useRoute();
const { can } = useCan();
const view = computed(() =>
    can('building_membership.view') &&
    (route.query.view === 'people' || !can('building_access.view'))
        ? 'people'
        : 'grants',
);
</script>

<template>
    <PeopleListing v-if="view === 'people'" />
    <GrantsListing v-else />
</template>
