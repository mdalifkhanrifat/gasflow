<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import OwnersListing from './OwnersListing.vue';
import VendorsListing from './VendorsListing.vue';

// Ownership & vendor history of one building (D81-6D): its owners, or with
// ?view=vendors its gas vendors. One list at a time, read with ownership.view;
// meta.manages of each list says whether the user changes it.
const props = defineProps<{ building: string }>();
const route = useRoute();
const view = computed(() =>
    route.query.view === 'vendors' ? 'vendors' : 'owners',
);
</script>

<template>
    <VendorsListing v-if="view === 'vendors'" :building="props.building" />
    <OwnersListing v-else :building="props.building" />
</template>
