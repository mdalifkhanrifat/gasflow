<script setup lang="ts">
import ZonesListing from './ZonesListing.vue';

// System setup of one building (D80-6F): its pipeline zones. Read with
// setup.view; meta.manages of the list says whether the user changes it
// (setup.manage and module.system_setup in the building's plan).
const props = defineProps<{ building: string }>();
</script>

<template>
    <ZonesListing :building="props.building" />
</template>
