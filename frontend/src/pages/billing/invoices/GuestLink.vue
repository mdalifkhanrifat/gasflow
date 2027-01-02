<script setup lang="ts">
import { Copy, Link } from '@lucide/vue';
import { ref, useTemplateRef } from 'vue';
import { ApiValidationError, readJson, writeJson } from '@/api/client';
import UiInput from '@/components/ui/UiInput.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { formatDateTime, formatNumber } from '@/lib/format';

interface CustomerLink {
    expires_at: string;
    opened_days: number;
    opened_at: string | null;
}

// The link that shows this bill to its customer without signing in, for who
// bills it (meta.links). Its address is known only right after it was made.
const props = defineProps<{ invoiceUrl: string }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const field = useTemplateRef<HTMLElement>('field');
const url = `${props.invoiceUrl}/link`;
const link = ref<CustomerLink | null>();
const address = ref('');
const busy = ref(false);
const failed = ref(false);

async function load(): Promise<void> {
    failed.value = false;
    try {
        link.value = (
            (await readJson(url)) as { data: CustomerLink | null }
        ).data;
    } catch {
        failed.value = true;
    }
}
void load();

async function change(act: () => Promise<void>): Promise<void> {
    busy.value = true;
    try {
        await act();
    } catch (error) {
        notify(
            (error instanceof ApiValidationError && error.firstMessage) ||
                t('module.save_failed'),
            'danger',
        );
    } finally {
        busy.value = false;
    }
}

const make = (): Promise<void> =>
    change(async () => {
        const made = (await writeJson(url, {}, 'POST')) as {
            data: CustomerLink;
            meta: { url: string };
        };
        link.value = made.data;
        address.value = made.meta.url;
    });

const revoke = (): Promise<void> =>
    change(async () => {
        await writeJson(url, {}, 'DELETE');
        link.value = null;
        address.value = '';
        notify(t('customer_link.revoked'));
    });

// Without https the browser does not copy: the address is selected instead.
async function copy(): Promise<void> {
    try {
        await navigator.clipboard.writeText(address.value);
        notify(t('customer_link.copied'));
    } catch {
        field.value?.querySelector('input')?.select();
        notify(t('customer_link.copy_by_hand'), 'danger');
    }
}
const moment = (value: string): string => formatDateTime(value, locale.value);
</script>

<template>
    <section
        class="grid gap-3 rounded-panel border border-line bg-surface p-4 text-sm shadow-panel sm:p-6 print:hidden"
        aria-labelledby="customer-link-title"
    >
        <div>
            <h2
                id="customer-link-title"
                class="text-field-output font-semibold text-ink"
            >
                {{ t('customer_link.title') }}
            </h2>
            <p class="mt-1 text-xs text-ink-muted">
                {{ t('customer_link.hint') }}
            </p>
        </div>
        <div v-if="failed" class="flex flex-wrap items-center gap-3">
            <p role="alert" class="text-danger">
                {{ t('module.load_failed') }}
            </p>
            <button type="button" class="ui-button" @click="load">
                {{ t('module.retry') }}
            </button>
        </div>
        <template v-else-if="link !== undefined">
            <div v-if="address" ref="field" class="flex flex-wrap gap-2">
                <UiInput
                    class="min-w-0 grow basis-60"
                    readonly
                    :model-value="address"
                    :aria-label="t('customer_link.address')"
                />
                <button
                    type="button"
                    class="ui-button ui-button-primary"
                    @click="copy"
                >
                    <Copy />
                    {{ t('customer_link.copy') }}
                </button>
            </div>
            <p v-if="address" class="text-xs text-ink-muted">
                {{ t('customer_link.once') }}
            </p>
            <p v-if="link" class="text-ink">
                {{
                    t('customer_link.until').replace(
                        '{day}',
                        moment(link.expires_at),
                    )
                }}
                {{
                    link.opened_at
                        ? t('customer_link.opened')
                              .replace(
                                  '{days}',
                                  formatNumber(link.opened_days, locale),
                              )
                              .replace('{day}', moment(link.opened_at))
                        : t('customer_link.not_opened')
                }}
            </p>
            <div class="flex flex-wrap gap-2">
                <button
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="make"
                >
                    <Link />
                    {{ t(link ? 'customer_link.renew' : 'customer_link.make') }}
                </button>
                <button
                    v-if="link"
                    type="button"
                    class="ui-button"
                    :disabled="busy"
                    @click="revoke"
                >
                    {{ t('customer_link.revoke') }}
                </button>
            </div>
        </template>
    </section>
</template>
