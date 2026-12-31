import { computed, ref } from 'vue';
import { readJson, writeJson } from '@/api/client';
import {
    loadCurrentUser,
    useAuth,
    type BuildingRef,
    type OrganizationRef,
} from '@/composables/useAuth';

const buildings = ref<BuildingRef[]>([]);
let buildingsFor: string | null | undefined;

// The organization and building the user works in (D61): chosen on the
// server (PUT /api/v1/tenancy/organization|building), read back from /me.
// Platform staff switched into an organization see it here and may leave.
export function useWorkspace() {
    const { currentUser } = useAuth();
    const organization = computed(
        () => currentUser.value?.tenancy.organization ?? null,
    );
    const building = computed(
        () => currentUser.value?.tenancy.building ?? null,
    );
    const platformSwitch = computed(
        () => currentUser.value?.tenancy.platform_switch ?? false,
    );
    const organizations = computed<readonly OrganizationRef[]>(() => {
        const own = currentUser.value?.organizations ?? [];
        const current = organization.value;
        return current && !own.some((option) => option.id === current.id)
            ? [current, ...own]
            : own;
    });
    // Pages key their content by it, so a new context loads fresh data.
    const contextKey = computed(
        () => `${organization.value?.id ?? '-'}:${building.value?.id ?? '-'}`,
    );

    async function loadBuildings(): Promise<void> {
        const id = organization.value?.id ?? null;
        if (id === buildingsFor) {
            return;
        }
        buildingsFor = id;
        if (!id) {
            buildings.value = [];
            return;
        }
        try {
            const payload = (await readJson('/api/v1/tenancy/buildings')) as {
                data?: BuildingRef[];
            };
            buildings.value = payload.data ?? [];
        } catch (error) {
            // Asked again next time.
            buildingsFor = undefined;
            throw error;
        }
    }

    async function refresh(): Promise<void> {
        await loadCurrentUser();
        await loadBuildings();
    }

    // After a building was added, changed or deleted: read the choices again
    // (and the chosen building, which may no longer be available).
    async function reloadBuildings(): Promise<void> {
        buildingsFor = undefined;
        await refresh();
    }

    async function chooseOrganization(id: string): Promise<void> {
        await writeJson('/api/v1/tenancy/organization', { organization: id });
        await refresh();
    }

    async function chooseBuilding(id: string): Promise<void> {
        await writeJson('/api/v1/tenancy/building', { building: id || null });
        await refresh();
    }

    async function switchInto(id: string): Promise<void> {
        await writeJson('/api/v1/tenancy/platform-switch', {
            organization: id,
        });
        await refresh();
    }

    async function leaveSwitch(): Promise<void> {
        await writeJson('/api/v1/tenancy/platform-switch', {}, 'DELETE');
        await refresh();
    }

    return {
        organization,
        building,
        organizations,
        buildings,
        platformSwitch,
        contextKey,
        loadBuildings,
        reloadBuildings,
        chooseOrganization,
        chooseBuilding,
        switchInto,
        leaveSwitch,
    };
}
