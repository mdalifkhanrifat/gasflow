<script setup lang="ts">
import { computed, ref, useTemplateRef, watchEffect } from 'vue';
import { ApiError, writeJson } from '@/api/client';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import PublicLayout from '@/layouts/PublicLayout.vue';
import CustomerBills, { type BillAccount } from './CustomerBills.vue';

// A customer's own bills (V7.84): the meter number and the registered mobile
// number, together. Nothing is kept: leaving the page asks for both again.
const { t } = useLocale();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const form = useTemplateRef<HTMLFormElement>('form');
const meterNumber = ref('');
const phone = ref('');
const failure = ref<'my_bills.too_many' | 'module.load_failed'>();
const busy = ref(false);
const accounts = ref<BillAccount[]>([]);
const found = computed(() => accounts.value.length > 0);

watchEffect(() => {
    document.title = t('my_bills.title') + ' - GasFlow';
});

async function submit(): Promise<void> {
    clear();
    failure.value = undefined;
    busy.value = true;
    try {
        accounts.value = (
            (await writeJson(
                '/api/v1/guest/bills',
                { meter_number: meterNumber.value, phone: phone.value },
                'POST',
            )) as { data: BillAccount[] }
        ).data;
        window.scrollTo({ top: 0 });
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            failure.value =
                error instanceof ApiError && error.status === 429
                    ? 'my_bills.too_many'
                    : 'module.load_failed';
        }
    } finally {
        busy.value = false;
    }
}
function leave(): void {
    accounts.value = [];
    meterNumber.value = '';
    phone.value = '';
}
</script>

<template>
    <PublicLayout>
        <main
            v-if="found"
            class="mx-auto grid w-full max-w-4xl grow content-start gap-8 px-4 py-6 sm:px-6 print:max-w-none print:p-0"
        >
            <CustomerBills
                v-for="(account, index) in accounts"
                :key="index"
                :account="account"
            />
            <button
                type="button"
                class="ui-button justify-self-start print:hidden"
                @click="leave"
            >
                {{ t('my_bills.leave') }}
            </button>
        </main>
        <main
            v-else
            class="public-stage grid grow place-items-center px-4 py-12"
        >
            <section
                class="w-full max-w-sm rounded-panel border border-line bg-surface p-5 shadow-panel sm:p-7"
            >
                <h1 class="text-page-title font-bold text-ink">
                    {{ t('my_bills.title') }}
                </h1>
                <form
                    ref="form"
                    class="mt-4 grid gap-4"
                    novalidate
                    @submit.prevent="submit"
                >
                    <p class="text-sm text-ink-muted">
                        {{ t('my_bills.hint') }}
                    </p>
                    <FormField
                        v-slot="{ control }"
                        :label="t('meters.number')"
                        :error="errors.meter_number"
                        required
                    >
                        <UiInput
                            v-bind="control"
                            v-model="meterNumber"
                            name="meter_number"
                            autocomplete="off"
                            autocapitalize="characters"
                            class="w-full"
                        />
                    </FormField>
                    <FormField
                        v-slot="{ control }"
                        :label="t('my_bills.phone')"
                        :error="errors.phone"
                        required
                    >
                        <UiInput
                            v-bind="control"
                            v-model="phone"
                            name="phone"
                            type="tel"
                            autocomplete="tel"
                            class="w-full"
                        />
                    </FormField>
                    <p
                        v-if="failure"
                        role="alert"
                        class="text-field-hint text-danger"
                    >
                        {{ t(failure) }}
                    </p>
                    <button
                        type="submit"
                        class="ui-button ui-button-primary justify-center"
                        :disabled="busy"
                    >
                        {{ t('my_bills.show') }}
                    </button>
                </form>
            </section>
        </main>
    </PublicLayout>
</template>
