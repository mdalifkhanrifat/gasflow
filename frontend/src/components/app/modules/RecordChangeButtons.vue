<script setup lang="ts">
// The edit, status and delete buttons of a row (ModuleListing's row-actions);
// `only` keeps those a record has (all three when left out).
import { CircleCheck, Pencil, Trash2 } from '@lucide/vue';
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';

type Change = 'edit' | 'status' | 'remove';
const props = defineProps<{ record: string; only?: readonly Change[] }>();
const emit = defineEmits<{ edit: []; status: []; remove: [] }>();
const { t } = useLocale();
const buttons = computed(() =>
    [
        {
            change: 'edit' as const,
            label: t('module.edit'),
            icon: Pencil,
            press: () => emit('edit'),
        },
        {
            change: 'status' as const,
            label: t('module.change_status'),
            icon: CircleCheck,
            press: () => emit('status'),
        },
        {
            change: 'remove' as const,
            label: t('module.delete'),
            icon: Trash2,
            press: () => emit('remove'),
        },
    ].filter(({ change }) => props.only?.includes(change) ?? true),
);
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
