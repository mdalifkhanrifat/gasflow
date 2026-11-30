import { useAuth } from '@/composables/useAuth';

export type PermissionCheck = string | readonly string[];

// What the signed-in user may do in the request's context, from the
// permission codes of GET /api/v1/me (D62). A hint for navigation and
// buttons only: the server checks every action again. A list means any one
// of its codes.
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

    return { can };
}
