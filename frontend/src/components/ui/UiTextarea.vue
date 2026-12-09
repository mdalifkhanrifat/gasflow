<script setup lang="ts">
import { useTemplateRef } from 'vue';

// Multi-line text with the shared control styles (UiInput's sibling).
const model = defineModel<string>();
const element = useTemplateRef<HTMLTextAreaElement>('element');

defineExpose({ focus: () => element.value?.focus() });
</script>

<template>
    <textarea
        ref="element"
        v-model="model"
        class="ui-control ui-textarea"
    ></textarea>
</template>
