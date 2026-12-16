<script lang="ts">
export interface SearchOption {
    value: string;
    label: string;
}
</script>

<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useLocale } from '@/composables/useLocale';

// A choice from a list too long to send whole, such as the customers: what
// is typed asks search() for the matching options, and the first one found
// stays chosen until the user picks another. The form's label and messages
// belong to the select (bind FormField's control to it).
defineOptions({ inheritAttrs: false });
const model = defineModel<string>({ required: true });
const props = defineProps<{
    search: (text: string) => Promise<readonly SearchOption[]>;
    autofocus?: boolean;
}>();
const { t } = useLocale();
const text = ref('');
const options = ref<readonly SearchOption[]>([]);
let timer: ReturnType<typeof setTimeout> | undefined;
let asked = 0;

async function find(): Promise<void> {
    const ask = ++asked;
    let found: readonly SearchOption[] = [];
    try {
        found = await props.search(text.value.trim());
    } catch {
        // Nothing to choose; the save then stays disabled.
    }
    if (ask !== asked) {
        return;
    }
    options.value = found;
    if (!found.some(({ value }) => value === model.value)) {
        model.value = found[0]?.value ?? '';
    }
}

watch(text, () => {
    clearTimeout(timer);
    timer = setTimeout(() => void find(), 300);
});
onBeforeUnmount(() => clearTimeout(timer));
void find();
</script>

<template>
    <div class="grid gap-2">
        <UiInput
            v-model="text"
            type="search"
            class="w-full"
            :placeholder="t('module.search')"
            :aria-label="t('module.search')"
            :autofocus="autofocus"
            maxlength="120"
        />
        <NativeSelect v-bind="$attrs" v-model="model" class="w-full">
            <option v-if="!options.length" value="" disabled>
                {{ t('module.no_match') }}
            </option>
            <option
                v-for="option in options"
                :key="option.value"
                :value="option.value"
            >
                {{ option.label }}
            </option>
        </NativeSelect>
    </div>
</template>
