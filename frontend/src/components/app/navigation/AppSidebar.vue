<script lang="ts">
import { ref } from 'vue';

const expanded = ref(new Set<string>(['navigation.platform']));
</script>

<script setup lang="ts">
import { computed, nextTick, useId, useTemplateRef, watch } from 'vue';
import { Ellipsis, Search } from '@lucide/vue';
import { useRoute } from 'vue-router';
import BrandLogo from '@/components/app/BrandLogo.vue';
import SidebarSearch from '@/components/app/navigation/SidebarSearch.vue';
import WorkspaceSwitcher from '@/components/app/navigation/WorkspaceSwitcher.vue';
import { useAuth } from '@/composables/useAuth';
import { useCan } from '@/composables/useCan';
import { useLocale } from '@/composables/useLocale';
import { useWorkspace } from '@/composables/useWorkspace';
import {
    dashboardNavigationItem,
    navigation,
    type SearchEntry,
} from '@/config/navigation';
import { initialsOf } from '@/lib/format';

defineProps<{ compact?: boolean }>();
const { t } = useLocale();
const emit = defineEmits<{
    navigate: [];
    profile: [opener: HTMLElement];
    expandSearch: [];
}>();
const search = useTemplateRef('sidebarSearch');
const sidebarNav = useTemplateRef<HTMLElement>('sidebarNav');
defineExpose({ focusSearch: () => search.value?.focus() });

const { currentUser } = useAuth();
const { organization } = useWorkspace();
const { canOpen, hasFeature } = useCan();
// A page the user may not open is left out, and so is a group or item whose
// plan feature the context lacks; pages still to come stay listed.
const groups = computed(() =>
    navigation
        .filter((group) => !('feature' in group) || hasFeature(group.feature))
        .map((group) => ({
            ...group,
            items: group.items.filter((item) =>
                canOpen({
                    permission:
                        'permission' in item ? item.permission : undefined,
                    feature: 'feature' in item ? item.feature : undefined,
                    needsOrganization: 'needsOrganization' in item,
                    takesReadings: 'takesReadings' in item,
                }),
            ),
        })),
);
const accountRole = computed(() =>
    currentUser.value?.platform_roles.length
        ? t('navigation.platform_admin')
        : (currentUser.value?.tenancy.organization?.name ?? ''),
);
const route = useRoute();
const sidebarId = useId();
const activeRoute = computed(() => route.meta.navigationRoute ?? route.name);
const activeGroup = computed(
    () =>
        navigation.find((group) =>
            group.items.some(
                (item) => 'route' in item && item.route === activeRoute.value,
            ),
        )?.label,
);

watch(
    activeGroup,
    (group) => {
        if (group) {
            expanded.value.add(group);
        }
    },
    { immediate: true },
);

function toggleGroup(group: string): void {
    if (expanded.value.has(group)) {
        expanded.value.delete(group);
    } else {
        expanded.value.add(group);
    }
}

async function revealSearchItem(entry: SearchEntry): Promise<void> {
    if (!entry.group) {
        return;
    }

    expanded.value.add(entry.group);
    await nextTick();
    const item = sidebarNav.value?.querySelector<HTMLElement>(
        `[data-menu-item="${entry.label}"]`,
    );
    item?.focus({ preventScroll: true });
    item?.scrollIntoView({ block: 'nearest' });
}
</script>

<template>
    <div
        class="sidebar flex h-full min-h-0 flex-col bg-nav text-nav-ink"
        :data-compact="compact || undefined"
    >
        <div class="sidebar-brand flex shrink-0 px-5 pt-5 pb-4">
            <BrandLogo :compact="compact" />
        </div>
        <div
            v-if="!compact"
            class="mx-3 mb-2 shrink-0 rounded-control border border-nav-line bg-nav-workspace px-3 py-2.5"
        >
            <p
                class="text-xs font-semibold tracking-wide text-nav-muted uppercase"
            >
                {{ t('navigation.workspace') }}
            </p>
            <p class="mt-0.5 truncate text-sm font-semibold">
                {{ organization?.name ?? accountRole }}
            </p>
            <WorkspaceSwitcher placement="sidebar" />
        </div>
        <nav
            ref="sidebarNav"
            :aria-label="t('navigation.main')"
            class="sidebar-scroll min-h-0 grow overflow-x-hidden overflow-y-auto px-3 pb-3"
        >
            <RouterLink
                :to="{ name: dashboardNavigationItem.route }"
                class="sidebar-item"
                exact-active-class="sidebar-item-active"
                :title="compact ? t(dashboardNavigationItem.label) : undefined"
                @click="emit('navigate')"
            >
                <component :is="dashboardNavigationItem.icon" />
                <span :class="{ 'sr-only': compact }">{{
                    t(dashboardNavigationItem.label)
                }}</span>
            </RouterLink>
            <button
                v-if="compact"
                type="button"
                class="sidebar-item mt-2"
                :aria-label="t('topbar.search')"
                :title="t('topbar.search')"
                @click="emit('expandSearch')"
            >
                <Search />
            </button>
            <SidebarSearch
                v-else
                ref="sidebarSearch"
                @navigate="emit('navigate')"
                @reveal="revealSearchItem"
            />
            <section
                v-for="(group, index) in groups"
                :key="group.label"
                class="sidebar-group"
            >
                <h2>
                    <button
                        type="button"
                        class="sidebar-item sidebar-group-trigger"
                        :class="{
                            'sidebar-group-current':
                                activeGroup === group.label,
                        }"
                        :aria-expanded="expanded.has(group.label)"
                        :aria-controls="`${sidebarId}-group-${index}`"
                        :title="compact ? t(group.label) : undefined"
                        @click="toggleGroup(group.label)"
                    >
                        <component :is="group.icon" />
                        <span :class="{ 'sr-only': compact }">{{
                            t(group.label)
                        }}</span>
                        <span
                            v-if="!compact"
                            aria-hidden="true"
                            class="sidebar-group-chevron"
                            :class="{
                                'sidebar-group-chevron-open': expanded.has(
                                    group.label,
                                ),
                            }"
                        ></span>
                    </button>
                </h2>
                <ul
                    v-show="expanded.has(group.label)"
                    :id="`${sidebarId}-group-${index}`"
                    class="sidebar-submenu grid gap-0.5"
                >
                    <li v-for="item in group.items" :key="item.label">
                        <RouterLink
                            v-if="'route' in item"
                            :to="{ name: item.route }"
                            class="sidebar-item"
                            :class="{
                                'sidebar-item-active':
                                    item.route === activeRoute,
                            }"
                            :title="compact ? t(item.label) : undefined"
                            @click="emit('navigate')"
                        >
                            <component :is="item.icon" />
                            <span :class="{ 'sr-only': compact }">{{
                                t(item.label)
                            }}</span>
                        </RouterLink>
                        <span
                            v-else
                            class="sidebar-item"
                            tabindex="-1"
                            :data-menu-item="item.label"
                            :title="compact ? t(item.label) : undefined"
                        >
                            <component :is="item.icon" />
                            <span :class="{ 'sr-only': compact }">{{
                                t(item.label)
                            }}</span>
                        </span>
                    </li>
                </ul>
            </section>
        </nav>
        <div
            class="sidebar-footer flex shrink-0 items-center gap-2.5 border-t border-nav-line px-5 pt-3"
        >
            <span
                class="grid size-8 shrink-0 place-items-center rounded-full bg-nav-avatar text-xs font-bold text-nav-avatar-ink"
                aria-hidden="true"
                >{{ initialsOf(currentUser?.user.name) }}</span
            >
            <div v-if="!compact" class="min-w-0">
                <p class="truncate text-xs font-semibold">
                    {{ currentUser?.user.name }}
                </p>
                <p class="truncate text-footer text-nav-muted">
                    {{ accountRole }}
                </p>
            </div>
            <button
                v-if="!compact"
                type="button"
                class="sidebar-profile-more ml-auto grid size-7 shrink-0 place-items-center rounded-control text-nav-muted"
                :aria-label="t('topbar.account')"
                :title="t('topbar.account')"
                @click="emit('profile', $event.currentTarget as HTMLElement)"
            >
                <Ellipsis />
            </button>
        </div>
    </div>
</template>
