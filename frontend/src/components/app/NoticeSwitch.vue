<script setup lang="ts">
import { Bell, BellOff } from '@lucide/vue';
import { computed } from 'vue';
import { ApiValidationError } from '@/api/client';
import { useLocale } from '@/composables/useLocale';
import { useNotices } from '@/composables/useNotices';
import { useToast } from '@/composables/useToast';

// Turns notices on this phone on; with `full` it also says when they are on,
// turns them off, and explains why they cannot be turned on.
const { full = false } = defineProps<{ full?: boolean }>();
const { t } = useLocale();
const { notify } = useToast();
const { state, busy, load, turnOn, turnOff } = useNotices();
void load(full).catch(() => undefined);

const text = computed(() => {
    // The first time a browser may take half a minute.
    if (busy.value && state.value === 'off') {
        return t('notices.turning_on');
    }
    switch (state.value) {
        case 'off':
            return t('notices.offer');
        case 'on':
            return t('notices.on');
        case 'blocked':
            return t('notices.blocked');
        case 'install':
            return t('notices.install');
        case 'unsupported':
            return t('notices.unsupported');
        case 'unavailable':
            return t('notices.unavailable');
        default:
            return t('notices.unknown');
    }
});

async function change(): Promise<void> {
    const on = state.value === 'on';
    try {
        if (on) {
            await turnOff();
            notify(t('notices.turned_off'));
        } else if (await turnOn()) {
            notify(t('notices.turned_on'));
        } else if (state.value === 'blocked') {
            notify(t('notices.blocked'), 'warning');
        }
    } catch (error) {
        notify(
            (error instanceof ApiValidationError && error.firstMessage) ||
                t(on ? 'module.save_failed' : 'notices.failed'),
            'danger',
        );
    }
}
</script>

<template>
    <div
        v-if="full || state === 'off'"
        class="flex flex-wrap items-center justify-between gap-3"
    >
        <p role="status" class="min-w-0 flex-1 basis-48 text-sm text-ink">
            {{ text }}
        </p>
        <button
            v-if="state === 'off' || state === 'on'"
            type="button"
            class="ui-button"
            :disabled="busy"
            @click="change"
        >
            <component :is="state === 'on' ? BellOff : Bell" />
            {{ t(state === 'on' ? 'notices.turn_off' : 'notices.turn_on') }}
        </button>
    </div>
</template>
