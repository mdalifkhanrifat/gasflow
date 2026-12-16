<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { ref } from 'vue';
import { RouterLink } from 'vue-router';
import { readJson } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { type Building, buildingsUrl } from './buildings';

// The head of the ownership page: back to Buildings, the building, and the
// two lists as tabs (links, so the URL keeps the view).
const props = defineProps<{
    building: string;
    current: 'owners' | 'vendors';
}>();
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
    <nav class="detail-tabs" :aria-label="t('ownership.views')">
        <RouterLink
            :to="{ name: 'building-ownership', params: { building } }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'owners' ? 'page' : undefined"
        >
            {{ t('ownership.owners_view') }}
        </RouterLink>
        <RouterLink
            :to="{
                name: 'building-ownership',
                params: { building },
                query: { view: 'vendors' },
            }"
            class="detail-tab inline-flex items-center"
            :aria-current="current === 'vendors' ? 'page' : undefined"
        >
            {{ t('ownership.vendors_view') }}
        </RouterLink>
    </nav>
</template>
