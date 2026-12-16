<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import SetupTasksListing from './SetupTasksListing.vue';
import ZonesListing from './ZonesListing.vue';

// System setup of one building (D80-6F): its setup tasks, or with
// ?view=zones its pipeline zones. Read with setup.view; meta.manages of each
// list says whether the user changes it (setup.manage and
// module.system_setup in the building's plan).
const props = defineProps<{ building: string }>();
const route = useRoute();
const view = computed(() => (route.query.view === 'zones' ? 'zones' : 'tasks'));
</script>

<template>
    <ZonesListing v-if="view === 'zones'" :building="props.building" />
    <SetupTasksListing v-else :building="props.building" />
</template>
