<script setup lang="ts" generic="Work extends string">
import { useTemplateRef } from 'vue';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import type { Fact } from './tariffs';

// The details of one price or schedule and what can be done with it. The
// page does the work; the first one that approves is the main button.
defineProps<{
    title: string;
    status?: { entity: string; value: string };
    facts: readonly Fact[];
    works: readonly Work[];
    hint?: string;
    label: (work: Work) => string;
    busy: boolean;
    // Shown here: a toast would lie behind the sheet.
    refusal: string;
}>();
const emit = defineEmits<{ work: [work: Work] }>();
const { t } = useLocale();
const dialog = useTemplateRef('dialog');

defineExpose({
    open: () => dialog.value?.open(),
    close: () => dialog.value?.close(),
});
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="price-sheet-title"
        layout="sheet"
        :title="title"
        :description="t('tariffs.sheet_description')"
    >
        <div class="grid gap-5">
            <StatusBadge
                v-if="status"
                :entity="status.entity"
                :value="status.value"
                class="w-fit"
            />
            <dl class="grid gap-3 sm:grid-cols-2">
                <div v-for="fact in facts" :key="fact.label">
                    <dt class="text-field-label text-ink-muted">
                        {{ fact.label }}
                    </dt>
                    <dd
                        class="text-field-output font-medium break-words text-ink"
                    >
                        {{ fact.value }}
                    </dd>
                </div>
            </dl>
            <p v-if="hint" class="text-sm text-ink-muted">{{ hint }}</p>
            <div v-if="works.length" class="flex flex-wrap gap-2">
                <button
                    v-for="work in works"
                    :key="work"
                    type="button"
                    class="ui-button"
                    :class="{ 'ui-button-primary': work === 'approve' }"
                    :disabled="busy"
                    @click="emit('work', work)"
                >
                    {{ label(work) }}
                </button>
            </div>
            <p v-if="refusal" role="alert" class="text-sm text-danger">
                {{ refusal }}
            </p>
        </div>
    </FormDialog>
</template>
