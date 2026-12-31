<script setup lang="ts">
import { useTemplateRef } from 'vue';
import ConfirmDialog from '@/components/app/forms/ConfirmDialog.vue';
import { useLocale } from '@/composables/useLocale';
import { useUnsent } from '@/composables/useUnsent';
import { formatNumber } from '@/lib/format';
import type { Unsent } from '@/lib/phoneWork';

// The readings on this phone that the server does not have yet, of any
// building and period: nothing waits unseen.
defineProps<{
    // Whether its meter can be opened again to change it.
    canChange: (item: Unsent) => boolean;
}>();
const emit = defineEmits<{ change: [item: Unsent] }>();
const { t, locale } = useLocale();
const { unsent, sending, inFlight, discard, send } = useUnsent();
const confirm = useTemplateRef('confirm');

const nameOf = (item: Unsent): string => item.flat ?? item.meter.number;

async function remove(item: Unsent): Promise<void> {
    if (
        await confirm.value?.ask({
            title: t('round.discard'),
            message: t(
                item.sent !== null
                    ? 'round.discard_photo'
                    : item.tried || item.earlier
                      ? 'round.discard_tried'
                      : 'round.discard_message',
            ).replace('{meter}', nameOf(item)),
            confirm: t('module.delete'),
            danger: true,
        })
    ) {
        await discard(item);
    }
}
</script>

<template>
    <section v-if="unsent.length" aria-labelledby="round-unsent">
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
            <h2
                id="round-unsent"
                class="text-panel-title font-semibold text-ink"
            >
                {{ t('round.unsent') }}
                ({{ formatNumber(unsent.length, locale) }})
            </h2>
            <button
                type="button"
                class="ui-button"
                :disabled="sending"
                @click="send(true)"
            >
                {{ t(sending ? 'round.sending' : 'round.send_now') }}
            </button>
        </div>
        <ul
            class="divide-y divide-line overflow-hidden rounded-panel border border-line bg-surface"
        >
            <li
                v-for="item in unsent"
                :key="item.id"
                class="grid gap-2 px-4 py-3"
            >
                <div class="flex items-center gap-3">
                    <span class="min-w-0 grow">
                        <span
                            class="block font-semibold break-words text-ink"
                            >{{ nameOf(item) }}</span
                        >
                        <span class="block text-sm break-words text-ink-muted">
                            {{ item.meter.number }} · {{ item.building.name }}
                        </span>
                    </span>
                    <span class="shrink-0 font-semibold tabular-nums">
                        {{ formatNumber(Number(item.reading), locale, 6) }}
                    </span>
                </div>
                <p v-if="item.refusal" class="text-sm text-danger">
                    {{ item.refusal }}
                </p>
                <p
                    v-if="item.sent !== null || !item.refusal"
                    class="text-sm text-ink-muted"
                >
                    {{
                        t(
                            item.sent === null
                                ? 'round.waits'
                                : 'round.photo_waits',
                        )
                    }}
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        v-if="canChange(item)"
                        type="button"
                        class="ui-button"
                        :disabled="inFlight === item.id"
                        @click="emit('change', item)"
                    >
                        {{ t('round.change') }}
                    </button>
                    <button
                        type="button"
                        class="ui-button"
                        :disabled="inFlight === item.id"
                        @click="remove(item)"
                    >
                        {{ t('module.delete') }}
                    </button>
                </div>
            </li>
        </ul>
        <ConfirmDialog ref="confirm" title-id="discard-reading-title" />
    </section>
</template>
