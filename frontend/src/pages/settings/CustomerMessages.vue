<script setup lang="ts">
import { ArrowLeft } from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import UiBadge from '@/components/ui/UiBadge.vue';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import AppShell from '@/layouts/AppShell.vue';
import {
    eventLabel,
    messageChannels,
    messageEvents,
    type MessageText,
    messageTextsUrl,
    messageTextUrl,
} from '../billing/messages/messages';
import MessagePreview from './MessagePreview.vue';
import MessageTextDialog from './MessageTextDialog.vue';

interface Settings {
    default_locale: string;
    location_tracking_policy: string;
    customer_messages: string[];
}

// Which messages go to the customers of the organization and what they say
// (Phase 10C-2): seen by its members, changed with organization.update.
const { t } = useLocale();
const { can } = useCan();
const dialog = useTemplateRef('dialog');
const settings = ref<Settings>();
const texts = ref<MessageText[]>([]);
const switched = ref<string[]>([]);
const failed = ref(false);
const title = computed(() => t('navigation.customer_messages'));
const changes = computed(() => can('organization.update'));

const settingsIn = (payload: unknown) =>
    (payload as { data: { organization: Settings | null } }).data.organization;

function show(next: Settings | null): void {
    settings.value = next ?? undefined;
    switched.value = [...(next?.customer_messages ?? [])];
}
const { busy, write } = useRecordWrite(settingsIn, show);
const { busy: resetting, write: writeText } = useRecordWrite(
    (payload) => (payload as { data: MessageText }).data,
    replace,
);

watchEffect(() => {
    document.title = title.value + ' - GasFlow';
});

async function load(): Promise<void> {
    failed.value = false;
    try {
        const [read, list] = await Promise.all([
            readJson('/api/v1/tenancy/settings'),
            readJson(messageTextsUrl),
        ]);
        texts.value = (list as { data: MessageText[] }).data;
        show(settingsIn(read));
    } catch {
        failed.value = true;
    }
}
onMounted(() => void load());

// The settings are saved whole, so the others go along as they were read.
async function save(): Promise<void> {
    if (settings.value) {
        const { default_locale, location_tracking_policy } = settings.value;
        await write(
            '/api/v1/tenancy/settings',
            {
                default_locale,
                location_tracking_policy,
                customer_messages: switched.value,
            },
            t('module.saved'),
        );
    }
}

function replace(next: MessageText): void {
    texts.value = texts.value.map((text) =>
        messageTextUrl(text) === messageTextUrl(next) ? next : text,
    );
}

async function reset(text: MessageText): Promise<void> {
    await writeText(messageTextUrl(text), {}, t('module.saved'), {
        method: 'DELETE',
    });
}
</script>

<template>
    <AppShell :page-label="title">
        <div class="grid min-w-0 gap-4">
            <div>
                <RouterLink :to="{ name: 'settings' }" class="ui-button">
                    <ArrowLeft />
                    {{ t('navigation.settings') }}
                </RouterLink>
            </div>
            <PageHeading
                :title="title"
                :description="t('message.settings_intro')"
            />
            <StatePanel
                v-if="failed"
                state="error"
                :title="t('module.load_failed')"
            >
                <button type="button" class="ui-button" @click="load">
                    {{ t('module.retry') }}
                </button>
            </StatePanel>
            <template v-else-if="settings">
                <p
                    class="rounded-panel border border-line bg-surface p-3 text-sm text-ink"
                >
                    {{ t('message.sms_logged') }}
                </p>
                <DashboardPanel
                    :title="t('message.switches')"
                    :subtitle="t('message.switches_detail')"
                >
                    <form class="px-4 pb-4" @submit.prevent="save">
                        <fieldset
                            class="grid min-w-0 gap-4"
                            :disabled="busy || !changes"
                        >
                            <div
                                v-for="event in messageEvents"
                                :key="event"
                                role="group"
                                :aria-label="t(eventLabel(event))"
                            >
                                <p class="text-field-label font-medium">
                                    {{ t(eventLabel(event)) }}
                                </p>
                                <div class="mt-1.5 flex flex-wrap gap-5">
                                    <label
                                        v-for="channel in messageChannels"
                                        :key="channel"
                                        class="inline-flex min-h-8 items-center gap-2 text-sm"
                                    >
                                        <input
                                            v-model="switched"
                                            type="checkbox"
                                            name="customer_messages"
                                            class="ui-checkbox"
                                            :value="`${event}:${channel}`"
                                        />
                                        {{ t(`message.channel.${channel}`) }}
                                    </label>
                                </div>
                            </div>
                            <p class="text-xs text-ink-muted">
                                {{ t('message.reminders') }}
                            </p>
                            <div v-if="changes">
                                <button
                                    type="submit"
                                    class="ui-button ui-button-primary"
                                >
                                    {{ t('module.save') }}
                                </button>
                            </div>
                            <p v-else class="text-xs text-ink-muted">
                                {{ t('settings.read_only') }}
                            </p>
                        </fieldset>
                    </form>
                </DashboardPanel>
                <DashboardPanel
                    v-for="event in messageEvents"
                    :key="event"
                    :title="`${t('message.texts')}: ${t(eventLabel(event))}`"
                    :subtitle="t('message.texts_detail')"
                >
                    <ul class="grid gap-4 px-4 pb-4 lg:grid-cols-2">
                        <li
                            v-for="text in texts.filter(
                                (item) => item.event === event,
                            )"
                            :key="messageTextUrl(text)"
                            class="min-w-0"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <h3 class="text-sm font-medium">
                                    {{ t(`message.channel.${text.channel}`) }} ·
                                    {{
                                        t(`organizations.locale.${text.locale}`)
                                    }}
                                </h3>
                                <UiBadge :tone="text.own ? 'info' : 'neutral'">
                                    {{
                                        t(
                                            text.own
                                                ? 'message.own'
                                                : 'message.platform',
                                        )
                                    }}
                                </UiBadge>
                            </div>
                            <MessagePreview class="mt-2" :text="text" />
                            <div
                                v-if="changes"
                                class="mt-2 flex flex-wrap gap-2"
                            >
                                <button
                                    type="button"
                                    class="ui-button"
                                    @click="dialog?.open(text)"
                                >
                                    {{ t('message.edit') }}
                                </button>
                                <button
                                    v-if="text.own"
                                    type="button"
                                    class="ui-button"
                                    :disabled="resetting"
                                    @click="reset(text)"
                                >
                                    {{ t('message.reset') }}
                                </button>
                            </div>
                        </li>
                    </ul>
                </DashboardPanel>
            </template>
        </div>
        <MessageTextDialog ref="dialog" @changed="replace" />
    </AppShell>
</template>
