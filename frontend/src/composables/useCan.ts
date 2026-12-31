import { useAuth } from '@/composables/useAuth';

export type PermissionCheck = string | readonly string[];

// What the signed-in user may do in the request's context, from the
// permission codes of GET /api/v1/me (D62), and which plan features that
// context includes (its `features`, D73-3: the building's plan within the
// license). Hints for navigation and buttons only: the server checks every
// action again (the feature: middleware for features). A list of codes
// means any one of them.
export function useCan() {
    const { currentUser } = useAuth();

    function can(permission: PermissionCheck | undefined): boolean {
        if (permission === undefined) {
            return true;
        }
        const held = currentUser.value?.permissions ?? [];
        const wanted =
            typeof permission === 'string' ? [permission] : permission;
        return wanted.some((code) => held.includes(code));
    }

    function hasFeature(feature: string | undefined): boolean {
        return (
            feature === undefined ||
            (currentUser.value?.features ?? []).includes(feature)
        );
    }

    // A page or menu entry: its permission (any one), its plan feature and,
    // for a list of one organization's records, that organization.
    function canOpen(entry: {
        permission?: PermissionCheck;
        feature?: string;
        needsOrganization?: boolean;
        // For whoever submits readings in some building, chosen or not.
        takesReadings?: boolean;
    }): boolean {
        return (
            can(entry.permission) &&
            hasFeature(entry.feature) &&
            (!entry.takesReadings || !!currentUser.value?.takes_readings) &&
            (!entry.needsOrganization ||
                !!currentUser.value?.tenancy.organization)
        );
    }

    return { can, hasFeature, canOpen };
}
