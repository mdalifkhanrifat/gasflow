<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import { RouterLink } from 'vue-router';
import { readJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { type Building, buildingsUrl } from './buildings';

// The head of the setup page: back to Buildings and the building.
const props = defineProps<{ building: string }>();
const emit = defineEmits<{ loaded: [name: string] }>();
const { t } = useLocale();
const record = ref<Building>();

async function loadBuilding(): Promise<void> {
    try {
        const answer = (await readJson(
            `${buildingsUrl}/${props.building}`,
        )) as { data: Building };
        record.value = answer.data;
        emit('loaded', answer.data.name);
    } catch {
        // The list says that the building cannot be opened.
    }
}
void loadBuilding();
</script>

<template>
    <div class="flex flex-wrap items-center gap-3">
        <RouterLink :to="{ name: 'buildings' }" class="ui-button">
            <ArrowLeft />
            {{ t('buildings.title') }}
        </RouterLink>
        <p v-if="record" class="text-sm text-ink-muted">
            {{ record.name }} ({{ record.code }})
        </p>
    </div>
</template>
