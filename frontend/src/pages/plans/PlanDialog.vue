<script setup lang="ts">
import { computed, nextTick, ref, useTemplateRef } from 'vue';
import { writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import FormField from '@/components/app/forms/FormField.vue';
import UiInput from '@/components/ui/UiInput.vue';
import UiTextarea from '@/components/ui/UiTextarea.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { type Locale, locales, useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import {
    dataOf,
    type Feature,
    type Plan,
    planUrl,
    textIn,
    type Translated,
} from './plans';

// A new plan (a draft: fixed code, names, default features) or the names of
// one (platform.catalogue.manage). English is the base text; another
// language left empty falls back to it.
defineProps<{ features: Feature[] }>();
const emit = defineEmits<{ saved: [plan: Plan] }>();
const { t, locale } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi, focusFirstError } = useFormErrors();
const dialog = useTemplateRef('dialog');
const form = useTemplateRef<HTMLFormElement>('form');
const editing = ref<Plan>();
const code = ref('');
const name = ref<Record<Locale, string>>({ bn: '', en: '' });
const description = ref<Record<Locale, string>>({ bn: '', en: '' });
const chosen = ref<string[]>([]);
const busy = ref(false);
const title = computed(() =>
    editing.value
        ? t('plans.edit_names_of').replace(
              '{plan}',
              textIn(editing.value.name, locale.value),
          )
        : t('plans.new_plan'),
);

// The form's text: a language that only repeats English starts empty.
function texts(source: Translated | undefined): Record<Locale, string> {
    const english = source?.en ?? '';
    return {
        en: english,
        bn: source?.bn && source.bn !== english ? source.bn : '',
    };
}

async function open(plan?: Plan): Promise<void> {
    editing.value = plan;
    code.value = '';
    name.value = texts(plan?.name);
    description.value = texts(plan?.description);
    chosen.value = [];
    clear();
    await nextTick();
    dialog.value?.open();
}

function sent(source: Record<Locale, string>): Record<Locale, string | null> {
    return Object.fromEntries(
        locales.map((language) => [language, source[language].trim() || null]),
    ) as Record<Locale, string | null>;
}

async function submit(): Promise<void> {
    clear();
    busy.value = true;
    const body = {
        name: sent(name.value),
        description: sent(description.value),
    };
    try {
        const payload = editing.value
            ? await writeJson(planUrl(editing.value), body)
            : await writeJson(
                  '/api/v1/plans',
                  {
                      ...body,
                      code: code.value.trim().toUpperCase(),
                      features: chosen.value,
                  },
                  'POST',
              );
        const plan = dataOf<Plan>(payload);
        dialog.value?.close();
        notify(t(editing.value ? 'plans.names_saved' : 'plans.plan_created'));
        emit('saved', plan);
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
        title-id="plan-dialog-title"
        layout="sheet"
        :title="title"
        :description="t('plans.names_description')"
    >
        <form ref="form" class="grid gap-4" novalidate @submit.prevent="submit">
            <FormField
                v-if="!editing"
                v-slot="{ control }"
                :label="t('plans.code')"
                :hint="t('plans.code_hint')"
                :error="errors.code"
                required
            >
                <UiInput
                    v-bind="control"
                    v-model="code"
                    class="w-full uppercase"
                    autocomplete="off"
                    maxlength="40"
                />
            </FormField>
            <template v-for="language in ['en', 'bn'] as const" :key="language">
                <FormField
                    v-slot="{ control }"
                    :label="t(`plans.name_in.${language}`)"
                    :error="errors[`name.${language}`] ?? errors.name"
                    :required="language === 'en'"
                >
                    <UiInput
                        v-bind="control"
                        v-model="name[language]"
                        class="w-full"
                        maxlength="120"
                    />
                </FormField>
            </template>
            <template v-for="language in ['en', 'bn'] as const" :key="language">
                <FormField
                    v-slot="{ control }"
                    :label="t(`plans.description_in.${language}`)"
                    :error="errors[`description.${language}`]"
                >
                    <UiTextarea
                        v-bind="control"
                        v-model="description[language]"
                        class="w-full"
                        rows="2"
                        maxlength="1000"
                    />
                </FormField>
            </template>
            <fieldset v-if="!editing" class="grid gap-2">
                <legend class="mb-1 text-field-label text-ink-muted">
                    {{ t('plans.defaults') }}
                </legend>
                <label
                    v-for="feature in features"
                    :key="feature.code"
                    class="flex items-center gap-2 text-sm text-ink"
                >
                    <input
                        v-model="chosen"
                        type="checkbox"
                        class="ui-checkbox"
                        :value="feature.code"
                    />
                    {{ textIn(feature.description, locale) }}
                </label>
                <p
                    v-if="errors.features"
                    role="alert"
                    class="text-field-hint text-danger"
                >
                    {{ errors.features }}
                </p>
            </fieldset>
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
                    {{ t(editing ? 'module.save' : 'plans.create') }}
                </button>
            </div>
        </form>
    </FormDialog>
</template>
