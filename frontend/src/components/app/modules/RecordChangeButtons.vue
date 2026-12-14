<script setup lang="ts">
// The edit, status and delete buttons of a row (ModuleListing's row-actions).
import { CircleCheck, Pencil, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';

defineProps<{ record: string }>();
const emit = defineEmits<{ edit: []; status: []; remove: [] }>();
const { t } = useLocale();
const buttons = computed(() => [
    { label: t('module.edit'), icon: Pencil, press: () => emit('edit') },
    {
        label: t('module.change_status'),
        icon: CircleCheck,
        press: () => emit('status'),
    },
    { label: t('module.delete'), icon: Trash2, press: () => emit('remove') },
]);
</script>

<template>
    <button
        v-for="button in buttons"
        :key="button.label"
        type="button"
        class="table-action"
        :title="button.label"
        :aria-label="`${button.label}: ${record}`"
        @click="button.press"
    >
        <component :is="button.icon" />
    </button>
</template>
