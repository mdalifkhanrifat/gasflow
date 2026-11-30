<script lang="ts">
export interface OrganizationProfile {
    id: string;
    code: string;
    name: string;
    organization_type: string;
    status: string;
    legal_name: string | null;
    registration_no: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    default_locale: string;
    created_at: string;
}
</script>

<script setup lang="ts">
import { nextTick, ref, useTemplateRef } from 'vue';
import { writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import UiInput from '@/components/ui/UiInput.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { locales, useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';

// The profile of the request's organization (organization.update).
const emit = defineEmits<{ saved: [] }>();
const { t } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const draft = ref<Record<string, string>>({});
const busy = ref(false);
const organization = ref<OrganizationProfile>();
const fields = [
    'name',
    'legal_name',
    'registration_no',
    'email',
    'phone',
    'address',
] as const;

async function open(record: OrganizationProfile): Promise<void> {
    organization.value = record;
    draft.value = Object.fromEntries([
        ...fields.map((field) => [field, record[field] ?? '']),
        ['default_locale', record.default_locale],
    ]);
    clear();
    await nextTick();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    if (!organization.value) {
        return;
    }
    clear();
    busy.value = true;
    try {
        await writeJson(
            `/api/v1/organizations/${organization.value.id}`,
            Object.fromEntries(
                Object.entries(draft.value).map(([key, value]) => [
                    key,
                    value.trim() === '' ? null : value.trim(),
                ]),
            ),
        );
        dialog.value?.close();
        emit('saved');
    } catch (error) {
        if (fromApi(error)) {
            await focusFirstError(form.value);
        } else {
            notify(t('module.save_failed'), 'danger');
        }
    } finally {
        busy.value = false;
    }
}

defineExpose({ open });
</script>

<template>
    <FormDialog
        ref="dialog"
        title-id="organization-profile-title"
        :title="t('organizations.edit_profile')"
        :description="organization?.name"
        layout="sheet"
    >
        <form ref="form" class="grid gap-4" novalidate @submit.prevent="submit">
            <FormField
                v-for="field in fields"
                :key="field"
                v-slot="{ control }"
                :label="t(`organizations.${field}`)"
                :error="errors[field]"
                :required="field === 'name'"
            >
                <UiInput
                    v-bind="control"
                    v-model="draft[field]"
                    :type="field === 'email' ? 'email' : 'text'"
                    class="w-full"
                />
            </FormField>
            <FormField
                v-slot="{ control }"
                :label="t('organizations.default_locale')"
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
                        {{ t(`organizations.locale.${option}`) }}
                    </option>
                </NativeSelect>
            </FormField>
            <div class="flex flex-wrap justify-end gap-2">
                <button
                    type="button"
                    class="ui-button"
                    @click="dialog?.close()"
                >
                    {{ t('module.cancel') }}
                </button>
                <button
                    type="submit"
                    class="ui-button ui-button-primary"
                    :disabled="busy"
                >
                    {{ t('module.save') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
