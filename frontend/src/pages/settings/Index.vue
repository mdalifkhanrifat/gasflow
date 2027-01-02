<script setup lang="ts">
import {
    CreditCard,
    MessageSquareText,
    MonitorSmartphone,
    Trash2,
} from '@lucide/vue';
import { computed, onMounted, ref, useTemplateRef, watchEffect } from 'vue';
import { readJson } from '@/api/client';
import DashboardPanel from '@/components/app/dashboard/DashboardPanel.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import FormField from '@/components/app/forms/FormField.vue';
import PageHeading from '@/components/app/PageHeading.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useCan } from '@/composables/useCan';
import { useFormErrors } from '@/composables/useFormErrors';
import { locales, useLocale } from '@/composables/useLocale';
import { useRecordWrite } from '@/composables/useRecordWrite';
import AppShell from '@/layouts/AppShell.vue';
import { formatNumber } from '@/lib/format';
import { roleLabel } from '@/lib/roles';

const policies = ['off', 'optional', 'required'] as const;

interface Settings {
    // Null for platform staff outside an organization.
    organization: {
        id: string;
        name: string;
        default_locale: string;
        location_tracking_policy: string;
    } | null;
    security: { idle_session_minutes: number; mfa_roles: string[] };
}

// Settings (D73-7): the defaults of the request's organization, changed
// with organization.update, and the security rules, which are only shown.
const { t, locale } = useLocale();
const { can } = useCan();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const settings = ref<Settings>();
const failed = ref(false);
const draft = ref({ default_locale: '', location_tracking_policy: '' });

const parse = (payload: unknown) => (payload as { data: Settings }).data;

function show(next: Settings): void {
    settings.value = next;
    if (next.organization) {
        draft.value = {
            default_locale: next.organization.default_locale,
            location_tracking_policy:
                next.organization.location_tracking_policy,
        };
    }
}
const { busy, write } = useRecordWrite(parse, show);

watchEffect(() => {
    document.title = t('navigation.settings') + ' - GasFlow';
});

async function load(): Promise<void> {
    failed.value = false;
    try {
        show(parse(await readJson('/api/v1/tenancy/settings')));
    } catch {
        failed.value = true;
    }
}
onMounted(() => void load());

async function submit(): Promise<void> {
    clear();
    await write('/api/v1/tenancy/settings', draft.value, t('module.saved'), {
        onInvalid: (error) => {
            fromApi(error);
            void focusFirstError(form.value);
        },
    });
}

const rules = computed(() => {
    const security = settings.value?.security;
    return security
        ? [
              {
                  label: t('settings.idle'),
                  value: t('settings.idle_value').replace(
                      '{minutes}',
                      formatNumber(security.idle_session_minutes, locale.value),
                  ),
              },
              {
                  label: t('settings.mfa'),
                  value: security.mfa_roles
                      .map((code) => roleLabel(t, code))
                      .join(', '),
              },
              {
                  label: t('settings.trail'),
                  value: t('settings.trail_value'),
              },
          ]
        : [];
});

const links = computed(() =>
    (
        [
            {
                route: 'message-settings',
                label: 'navigation.customer_messages',
                icon: MessageSquareText,
                permission: 'billing.view',
            },
            {
                route: 'payment-gateways',
                label: 'navigation.payment_gateways',
                icon: CreditCard,
                permission: 'payment_gateway.manage',
            },
            {
                route: 'active-users',
                label: 'navigation.active_users',
                icon: MonitorSmartphone,
                permission: 'membership.view',
            },
            {
                route: 'recycle-bin',
                label: 'navigation.recycle_bin',
                icon: Trash2,
                permission: 'recycle_bin.view',
            },
        ] as const
    ).filter((link) => can(link.permission)),
);
</script>

<template>
    <AppShell :page-label="t('navigation.settings')">
        <div class="grid gap-4">
            <PageHeading
                :title="t('navigation.settings')"
                :description="t('settings.intro')"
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
            <div
                v-else-if="settings"
                class="grid min-w-0 items-start gap-3.5 lg:grid-cols-2"
            >
                <DashboardPanel
                    v-if="settings.organization"
                    :title="t('settings.defaults')"
                    :subtitle="settings.organization.name"
                >
                    <form
                        ref="form"
                        class="px-4 pb-4"
                        novalidate
                        @submit.prevent="submit"
                    >
                        <fieldset
                            class="grid min-w-0 gap-4"
                            :disabled="busy || !can('organization.update')"
                        >
                            <FormField
                                v-slot="{ control }"
                                :label="t('organizations.default_locale')"
                                :hint="t('settings.default_locale_hint')"
                                :error="errors.default_locale"
                                required
                            >
                                <NativeSelect
                                    v-bind="control"
                                    v-model="draft.default_locale"
                                    class="w-full"
                                >
                                    <option
                                        v-for="option in locales"
                                        :key="option"
                                        :value="option"
                                    >
                                        {{
                                            t(`organizations.locale.${option}`)
                                        }}
                                    </option>
                                </NativeSelect>
                            </FormField>
                            <FormField
                                v-slot="{ control }"
                                :label="t('settings.location')"
                                :hint="t('settings.location_hint')"
                                :error="errors.location_tracking_policy"
                                required
                            >
                                <NativeSelect
                                    v-bind="control"
                                    v-model="draft.location_tracking_policy"
                                    class="w-full"
                                >
                                    <option
                                        v-for="option in policies"
                                        :key="option"
                                        :value="option"
                                    >
                                        {{ t(`settings.location.${option}`) }}
                                    </option>
                                </NativeSelect>
                            </FormField>
                            <div v-if="can('organization.update')">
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
                <div class="grid min-w-0 gap-3.5">
                    <DashboardPanel
                        :title="t('settings.security')"
                        :subtitle="t('settings.security_detail')"
                    >
                        <dl class="grid gap-3 px-4 pb-4">
                            <div v-for="rule in rules" :key="rule.label">
                                <dt class="text-field-label text-ink-muted">
                                    {{ rule.label }}
                                </dt>
                                <dd
                                    class="mt-1 text-field-output font-medium text-ink"
                                >
                                    {{ rule.value }}
                                </dd>
                            </div>
                        </dl>
                    </DashboardPanel>
                    <DashboardPanel
                        v-if="links.length"
                        :title="t('settings.related')"
                    >
                        <nav
                            :aria-label="t('settings.related')"
                            class="flex flex-wrap gap-2 px-4 pb-4"
                        >
                            <RouterLink
                                v-for="link in links"
                                :key="link.route"
                                :to="{ name: link.route }"
                                class="ui-button"
                            >
                                <component :is="link.icon" />
                                {{ t(link.label) }}
                            </RouterLink>
                        </nav>
                    </DashboardPanel>
                </div>
            </div>
        </div>
    </AppShell>
</template>
