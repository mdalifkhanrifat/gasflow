import { computed, readonly, ref, shallowRef } from 'vue';
import {
    ApiError,
    ConnectionError,
    readJson,
    useDeviceId,
    writeJson,
} from '@/api/client';
import { dropSubscription } from '@/lib/pushSubscription';
import { forgetWork, rememberedUser, rememberUser } from '@/lib/phoneWork';

export interface OrganizationRef {
    id: string;
    code: string;
    name: string;
    organization_type: string;
    status: string;
}

export interface BuildingRef {
    id: string;
    code: string;
    name: string;
}

// GET /api/v1/me: who is signed in, where they may work, what they may do in
// the request's context and which plan features it includes (navigation
// hints only; the server checks again).
export interface CurrentUser {
    user: {
        id: string;
        name: string;
        email: string;
        phone: string | null;
        locale: string | null;
        email_verified: boolean;
        mfa_enabled: boolean;
        mfa_required: boolean;
        recovery_codes_left: number | null;
    };
    organizations: OrganizationRef[];
    platform_roles: string[];
    permissions: string[];
    features: string[];
    // Whether they submit readings in any building of the organization.
    takes_readings: boolean;
    // And nothing else: they start at the readings, not at the dashboard.
    only_takes_readings: boolean;
    tenancy: {
        organization: OrganizationRef | null;
        building: BuildingRef | null;
        platform_switch: boolean;
    };
}

type AuthStatus = 'unknown' | 'guest' | 'signed-in';

const deviceKey = 'gasflow.device_id';
const patience = 8000;
const current = shallowRef<CurrentUser | null>(null);
const status = ref<AuthStatus>('unknown');
// The server could not be asked: this is who was signed in on this phone, and
// only taking readings works (lib/phoneWork.ts).
const fromPhone = ref(false);
let loading: Promise<void> | null = null;

export function storedDeviceId(): string | null {
    try {
        return localStorage.getItem(deviceKey);
    } catch {
        return null;
    }
}

function storeDeviceId(id: string | null): void {
    try {
        if (id) {
            localStorage.setItem(deviceKey, id);
        } else {
            localStorage.removeItem(deviceKey);
        }
    } catch {
        // Without storage every sign-in registers the device again.
    }
    useDeviceId(id);
}

useDeviceId(storedDeviceId());

function isCurrentUser(payload: unknown): payload is { data: CurrentUser } {
    return (
        typeof payload === 'object' &&
        payload !== null &&
        'data' in payload &&
        typeof payload.data === 'object' &&
        payload.data !== null &&
        'user' in payload.data &&
        'permissions' in payload.data
    );
}

// A weak connection may leave a request without an answer for minutes. Where
// the phone knows the user it does not wait for that.
async function askWhoIsIn(): Promise<unknown> {
    const known =
        status.value === 'unknown' || fromPhone.value
            ? await rememberedUser().catch(() => undefined)
            : undefined;
    try {
        return await readJson(
            '/api/v1/me',
            known && AbortSignal.timeout(patience),
        );
    } catch (error) {
        if (
            known &&
            status.value === 'unknown' &&
            !(error instanceof ApiError)
        ) {
            current.value = known;
            status.value = 'signed-in';
            fromPhone.value = true;
        }
        throw error;
    }
}

export async function loadCurrentUser(): Promise<void> {
    try {
        const payload = await askWhoIsIn();
        if (!isCurrentUser(payload)) {
            throw new Error('Invalid current user response');
        }
        current.value = payload.data;
        status.value = 'signed-in';
        fromPhone.value = false;
        void rememberUser(payload.data).catch(() => undefined);
    } catch (error) {
        if (error instanceof ApiError && error.status === 401) {
            forgetCurrentUser();
            return;
        }
        throw error;
    } finally {
        loading = null;
    }
}

// The first navigation waits for one /me answer; later ones reuse it.
export async function ensureCurrentUser(): Promise<void> {
    if (status.value === 'unknown') {
        loading ??= loadCurrentUser();
        await loading.catch((error: unknown) => {
            if (!fromPhone.value) {
                throw error;
            }
        });
    }
}

export function forgetCurrentUser(): void {
    current.value = null;
    status.value = 'guest';
    fromPhone.value = false;
}

export function platformOfThisDevice(): 'web' | 'android' | 'ios' | 'desktop' {
    const agent = navigator.userAgent;
    if (/android/i.test(agent)) {
        return 'android';
    }
    if (/iphone|ipad|ipod/i.test(agent)) {
        return 'ios';
    }
    return 'web';
}

// Each installation registers once per user (PUT /api/v1/devices/{uuid}); a
// revoked device never comes back, so the app starts over with a new id.
// Notices that are on here for another user, or for nobody any more, end.
export async function registerDevice(retry = true): Promise<void> {
    const id = storedDeviceId() ?? crypto.randomUUID();
    storeDeviceId(id);
    const standalone = window.matchMedia('(display-mode: standalone)').matches;
    try {
        const { data } = (await writeJson(`/api/v1/devices/${id}`, {
            client_type: standalone ? 'pwa' : 'browser',
            platform: platformOfThisDevice(),
            locale: document.documentElement.lang || null,
        })) as { data: { push: boolean } };
        if (!data.push) {
            await dropSubscription().catch(() => undefined);
        }
    } catch (error) {
        if (retry && error instanceof ApiError && error.status === 422) {
            storeDeviceId(null);
            await registerDevice(false);
            return;
        }
        throw error;
    }
}

async function afterSignIn(): Promise<void> {
    await registerDevice().catch(() => undefined);
    await loadCurrentUser();
}

// The password step; `two-factor` asks for a code next (D63).
export async function signIn(
    email: string,
    password: string,
    remember: boolean,
): Promise<'signed-in' | 'two-factor'> {
    const payload = await writeJson(
        '/api/v1/auth/login',
        { email, password, remember },
        'POST',
    );
    if (
        typeof payload === 'object' &&
        payload !== null &&
        'two_factor' in payload &&
        payload.two_factor === true
    ) {
        return 'two-factor';
    }
    await afterSignIn();
    return 'signed-in';
}

export async function passTwoFactorChallenge(
    answer: { code: string } | { recovery_code: string },
): Promise<void> {
    await writeJson('/api/v1/auth/two-factor-challenge', answer, 'POST');
    await afterSignIn();
}

// Without a connection the server would keep them signed in, so then they
// stay so here too and it fails.
export async function signOut(): Promise<void> {
    try {
        await writeJson('/api/v1/auth/logout', {}, 'POST');
    } catch (error) {
        if (error instanceof ConnectionError) {
            throw error;
        }
    }
    forgetCurrentUser();
    await dropSubscription().catch(() => undefined);
    await forgetWork().catch(() => undefined);
}

export function useAuth() {
    return {
        currentUser: readonly(current),
        status: readonly(status),
        fromPhone: readonly(fromPhone),
        isSignedIn: computed(() => status.value === 'signed-in'),
        needsTwoFactor: computed(
            () =>
                !!current.value?.user.mfa_required &&
                !current.value.user.mfa_enabled,
        ),
        loadCurrentUser,
        signIn,
        passTwoFactorChallenge,
        signOut,
    };
}
