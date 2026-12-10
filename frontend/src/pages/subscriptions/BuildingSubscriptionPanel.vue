<script setup lang="ts">
import { computed } from 'vue';
import StatusBadge from '@/components/app/StatusBadge.vue';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import {
    type Subscription,
    subscriptionDates,
    subscriptionEntity,
    subscriptionTerms,
} from './subscriptions';

// One building's subscriptions, newest first: the running one with what the
// platform may do to it (status, renewal, plan), or a way to put the
// building on a plan; the ended ones folded away as its history.
const props = defineProps<{
    subscriptions: Subscription[];
    canManage: boolean;
    busy?: boolean;
}>();
const emit = defineEmits<{
    subscribe: [];
    status: [subscription: Subscription];
    renewal: [subscription: Subscription];
    plan: [subscription: Subscription];
}>();
const { t, locale } = useLocale();

const running = computed(() =>
    props.subscriptions.find((row) => row.is_running),
);
const history = computed(() =>
    props.subscriptions.filter((row) => !row.is_running),
);
</script>

<template>
    <div class="mt-2 grid gap-2 text-sm">
        <template v-if="running">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                <StatusBadge
                    :entity="subscriptionEntity"
                    :value="running.status"
                    compact
                />
                <span class="text-ink">{{
                    subscriptionTerms(running, locale, t)
                }}</span>
                <span class="text-ink-muted">{{
                    subscriptionDates(running, locale, t)
                }}</span>
            </div>
            <div v-if="canManage" class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="emit('status', running)"
                >
                    {{ t('subscriptions.change_status') }}
                </button>
                <button
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="emit('renewal', running)"
                >
                    {{
                        t(
                            running.cancel_at_period_end
                                ? 'subscriptions.keep_renewing'
                                : 'subscriptions.end_at_period_end',
                        )
                    }}
                </button>
                <button
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="emit('plan', running)"
                >
                    {{ t('subscriptions.change_plan') }}
                </button>
            </div>
        </template>
        <div v-else class="flex flex-wrap items-center justify-between gap-2">
            <p class="text-ink-muted">
                {{ t('organizations.no_subscription') }}
            </p>
            <button
                v-if="canManage"
                type="button"
                class="ui-button ui-button-primary"
                :disabled="busy"
                @click="emit('subscribe')"
            >
                {{ t('subscriptions.subscribe') }}
            </button>
        </div>

        <details v-if="history.length" class="text-xs">
            <summary class="cursor-pointer text-ink-muted">
                {{
                    t('subscriptions.history').replace(
                        '{count}',
                        formatNumber(history.length, locale),
                    )
                }}
            </summary>
            <ul class="mt-2 grid gap-1">
                <li
                    v-for="row in history"
                    :key="row.id"
                    class="flex flex-wrap items-center gap-x-2 gap-y-1"
                >
                    <StatusBadge
                        :entity="subscriptionEntity"
                        :value="row.status"
                        compact
                    />
                    <span class="text-ink">{{
                        subscriptionTerms(row, locale, t)
                    }}</span>
                    <span class="text-ink-muted">{{
                        subscriptionDates(row, locale, t)
                    }}</span>
                </li>
            </ul>
        </details>
    </div>
</template>
