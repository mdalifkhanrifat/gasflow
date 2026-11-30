<script setup lang="ts">
import { Copy, Download } from '@lucide/vue';
import { nextTick, onMounted, ref, useTemplateRef } from 'vue';
import FormField from '@/components/app/forms/FormField.vue';
import StatePanel from '@/components/app/feedback/StatePanel.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useTwoFactorSetup } from '@/composables/useTwoFactorSetup';
import { downloadText } from '@/lib/downloadCsv';

// Turning on two-factor sign-in, step by step: password (when not recent),
// scan the QR code or type the key, the first code, then the recovery codes.
// `renew` starts with a new secret (the old one stops working once the new
// one is confirmed).
const props = defineProps<{ renew?: boolean }>();
const emit = defineEmits<{ done: [] }>();
const { t } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const {
    step,
    qrSvg,
    secretKey,
    recoveryCodes,
    start,
    confirmPassword,
    confirmCode,
} = useTwoFactorSetup();
const form = useTemplateRef<HTMLFormElement>('form');
const password = ref('');
const code = ref('');
const busy = ref(true);
const failed = ref(false);

async function run(action: () => Promise<void>): Promise<void> {
    clear();
    failed.value = false;
    busy.value = true;
    try {
        await action();
        await nextTick();
        form.value?.querySelector<HTMLInputElement>('input')?.focus();
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            failed.value = true;
        }
    } finally {
        busy.value = false;
    }
}

function submit(): Promise<void> {
    return step.value === 'password'
        ? run(async () => {
              await confirmPassword(password.value);
              password.value = '';
          })
        : run(() => confirmCode(code.value));
}

async function copyCodes(): Promise<void> {
    await navigator.clipboard.writeText(recoveryCodes.value.join('\n'));
    notify(t('two_factor.codes_copied'));
}

onMounted(() => run(() => start(props.renew)));
</script>

<template>
    <StatePanel
        v-if="busy && step === 'scan' && !qrSvg"
        state="loading"
        :title="t('module.loading')"
    />
    <StatePanel
        v-else-if="failed && step === 'scan' && !qrSvg"
        state="error"
        :title="t('module.load_failed')"
    >
        <button
            type="button"
            class="ui-button"
            @click="run(() => start(renew))"
        >
            {{ t('module.retry') }}
        </button>
    </StatePanel>
    <div v-else-if="step === 'codes'" class="grid gap-4">
        <p class="text-sm text-ink">{{ t('two_factor.codes_intro') }}</p>
        <ul
            class="grid grid-cols-2 gap-2 rounded-control border border-line bg-surface-muted p-3 font-mono text-sm text-ink"
            :aria-label="t('two_factor.codes_title')"
        >
            <li v-for="item in recoveryCodes" :key="item">{{ item }}</li>
        </ul>
        <div class="flex flex-wrap gap-2">
            <button type="button" class="ui-button" @click="copyCodes">
                <Copy />
                {{ t('two_factor.copy') }}
            </button>
            <button
                type="button"
                class="ui-button"
                @click="
                    downloadText('gasflow-recovery-codes.txt', recoveryCodes)
                "
            >
                <Download />
                {{ t('two_factor.download') }}
            </button>
        </div>
        <button
            type="button"
            class="ui-button ui-button-primary justify-center"
            @click="emit('done')"
        >
            {{ t('two_factor.saved_codes') }}
        </button>
    </div>
    <form
        v-else
        ref="form"
        class="grid gap-4"
        novalidate
        @submit.prevent="submit"
    >
        <template v-if="step === 'password'">
            <p class="text-sm text-ink-muted">
                {{ t('two_factor.password_intro') }}
            </p>
            <FormField
                v-slot="{ control }"
                :label="t('auth.password')"
                :error="errors.password"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="password"
                    type="password"
                    autocomplete="current-password"
                    class="w-full"
                />
            </FormField>
        </template>
        <template v-else>
            <ol class="grid gap-1 text-sm text-ink">
                <li>{{ t('two_factor.scan_step') }}</li>
                <li>{{ t('two_factor.code_step') }}</li>
            </ol>
            <div
                class="two-factor-qr mx-auto rounded-control border border-line p-3"
                role="img"
                :aria-label="t('two_factor.qr_label')"
                v-html="qrSvg"
            ></div>
            <div class="grid gap-1">
                <p class="text-field-label font-medium text-ink">
                    {{ t('two_factor.key_label') }}
                </p>
                <code
                    class="rounded-control bg-surface-muted px-2.5 py-2 text-sm break-all text-ink"
                    >{{ secretKey }}</code
                >
            </div>
            <FormField
                v-slot="{ control }"
                :label="t('auth.code')"
                :error="errors.code"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="code"
                    inputmode="numeric"
                    autocomplete="one-time-code"
                    class="w-full"
                />
            </FormField>
        </template>
        <p v-if="failed" role="alert" class="text-field-hint text-danger">
            {{ t('two_factor.failed') }}
        </p>
        <button
            type="submit"
            class="ui-button ui-button-primary justify-center"
            :disabled="busy"
        >
            {{ t(step === 'password' ? 'two_factor.continue' : 'auth.verify') }}
        </button>
    </form>
</template>
