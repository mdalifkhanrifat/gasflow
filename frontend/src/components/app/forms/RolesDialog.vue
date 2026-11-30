<script setup lang="ts">
import { ref, useTemplateRef } from 'vue';
import { writeJson } from '@/api/client';
import FormDialog from '@/components/app/forms/FormDialog.vue';
import { useFormErrors } from '@/composables/useFormErrors';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { roleLabel } from '@/lib/roles';

// The roles of one member: organization roles (Users & Roles) or building
// roles of a placement (Tenancy & Building Access). The page names the
// endpoint; the body is { roles }.
const props = defineProps<{
    roles: readonly string[];
    url: (id: number) => string;
    titleId: string;
}>();
const emit = defineEmits<{ saved: [] }>();
const { t } = useLocale();
const { notify } = useToast();
const { errors, clear, fromApi } = useFormErrors();
const dialog = useTemplateRef('dialog');
const membershipId = ref<number>();
const memberName = ref('');
const chosen = ref<string[]>([]);
const busy = ref(false);

function open(member: {
    id: number;
    name: string;
    roles: readonly string[];
}): void {
    membershipId.value = member.id;
    memberName.value = member.name;
    chosen.value = [...member.roles];
    clear();
    dialog.value?.open();
}

async function submit(): Promise<void> {
    clear();
    busy.value = true;
    try {
        await writeJson(props.url(membershipId.value ?? 0), {
            roles: chosen.value,
        });
        dialog.value?.close();
        emit('saved');
    } catch (error) {
        if (!fromApi(error)) {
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
        :title-id="titleId"
        :title="t('users.roles_title')"
        :description="memberName"
    >
        <form class="grid gap-4" @submit.prevent="submit">
            <fieldset class="grid gap-2">
                <legend class="sr-only">{{ t('users.roles') }}</legend>
                <label
                    v-for="code in roles"
                    :key="code"
                    class="flex items-center gap-2 text-sm text-ink"
                >
                    <input
                        v-model="chosen"
                        type="checkbox"
                        class="ui-checkbox"
                        :value="code"
                    />
                    {{ roleLabel(t, code) }}
                </label>
            </fieldset>
            <p
                v-for="message in Object.values(errors)"
                :key="message"
                role="alert"
                class="text-field-hint text-danger"
            >
                {{ message }}
            </p>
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
