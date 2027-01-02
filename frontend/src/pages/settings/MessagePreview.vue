<script setup lang="ts">
import { computed } from 'vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import {
    filled,
    type MessageText,
    smsParts,
} from '../billing/messages/messages';

// A message as its customer sees it, with sample details; for an SMS also
// how many it is charged as.
const props = defineProps<{ text: MessageText }>();
const { t, locale } = useLocale();
const body = computed(() => filled(props.text.body, props.text.samples));
const size = computed(() =>
    t('message.sms_size')
        .replace('{characters}', formatNumber(body.value.length, locale.value))
        .replace('{parts}', formatNumber(smsParts(body.value), locale.value)),
);
</script>

<template>
    <div class="min-w-0 rounded-panel border border-line p-3 text-sm text-ink">
        <p
            v-if="text.channel === 'email'"
            class="font-semibold break-words"
            :lang="text.locale"
        >
            {{ filled(text.subject ?? '', text.samples) }}
        </p>
        <p class="break-words whitespace-pre-line" :lang="text.locale">
            {{ body }}
        </p>
        <p v-if="text.channel === 'sms'" class="mt-2 text-xs text-ink-muted">
            {{ size }}
        </p>
        <p
            v-else-if="text.event === 'invoice.issued'"
            class="mt-2 text-xs text-ink-muted"
        >
            {{ t('message.link_note') }}
        </p>
    </div>
</template>
