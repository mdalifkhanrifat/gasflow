<script setup lang="ts">
import { Undo2 } from '@lucide/vue';
import { onMounted, watch } from 'vue';
import { ConnectionError } from '@/api/client';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useLocale } from '@/composables/useLocale';
import { useToast } from '@/composables/useToast';
import { useWorkspace } from '@/composables/useWorkspace';

// The organization and building choice. The topbar shows it on wide
// screens; the sidebar (and the phone drawer) below that width.
defineProps<{ placement: 'topbar' | 'sidebar' }>();
const { t } = useLocale();
const { notify } = useToast();
const {
    organization,
    building,
    organizations,
    buildings,
    platformSwitch,
    loadBuildings,
    chooseOrganization,
    chooseBuilding,
    leaveSwitch,
} = useWorkspace();

async function run(action: () => Promise<void>): Promise<void> {
    try {
        await action();
    } catch {
        notify(t('workspace.change_failed'), 'danger');
    }
}

// Without a connection the banner says so already.
const load = () =>
    run(() =>
        loadBuildings().catch((error: unknown) => {
            if (!(error instanceof ConnectionError)) {
                throw error;
            }
        }),
    );

onMounted(load);
watch(() => organization.value?.id, load);
</script>

<template>
    <div
        class="workspace-switcher"
        :data-placement="placement"
        v-if="organizations.length || platformSwitch"
    >
        <label>
            <span class="sr-only">{{ t('topbar.organization') }}</span>
            <NativeSelect
                class="workspace-select workspace-organization"
                :model-value="organization?.id ?? ''"
                :disabled="platformSwitch"
                @update:model-value="
                    (value) => run(() => chooseOrganization(String(value)))
                "
            >
                <option v-if="!organization" value="" disabled>
                    {{ t('workspace.choose_organization') }}
                </option>
                <option
                    v-for="option in organizations"
                    :key="option.id"
                    :value="option.id"
                >
                    {{ option.name }}
                </option>
            </NativeSelect>
        </label>
        <button
            v-if="platformSwitch"
            type="button"
            class="ui-button-icon workspace-leave"
            :aria-label="t('workspace.leave_switch')"
            :title="t('workspace.leave_switch')"
            @click="run(leaveSwitch)"
        >
            <Undo2 />
        </button>
        <label v-if="organization">
            <span class="sr-only">{{ t('topbar.building') }}</span>
            <NativeSelect
                class="workspace-select workspace-building"
                :model-value="building?.id ?? ''"
                @update:model-value="
                    (value) => run(() => chooseBuilding(String(value)))
                "
            >
                <option value="">{{ t('topbar.all_buildings') }}</option>
                <option
                    v-for="option in buildings"
                    :key="option.id"
                    :value="option.id"
                >
                    {{ option.name }}
                </option>
            </NativeSelect>
        </label>
    </div>
</template>
