import { readonly, ref } from 'vue';
import { readJson, writeJson } from '@/api/client';
import {
    platformOfThisDevice,
    registerDevice,
    storedDeviceId,
    useAuth,
} from '@/composables/useAuth';
import {
    canReceive,
    currentSubscription,
    dropSubscription,
    madeWith,
    subscribe,
} from '@/lib/pushSubscription';

// Notices on this phone (Phase 7I): on only while the browser has a
// subscription and the server has it for this user. `install`: an iPhone
// allows them only in the installed app. `unavailable`: this installation
// sends none. The browser asks for permission only when the user turns
// them on.
type NoticeState =
    | 'unknown'
    | 'unavailable'
    | 'unsupported'
    | 'install'
    | 'blocked'
    | 'off'
    | 'on';

const state = ref<NoticeState>('unknown');
const busy = ref(false);
// Whose state it is.
let owner: string | undefined;

function withoutSubscription(): NoticeState {
    if (!canReceive()) {
        const standalone = window.matchMedia(
            '(display-mode: standalone)',
        ).matches;
        return platformOfThisDevice() === 'ios' && !standalone
            ? 'install'
            : 'unsupported';
    }
    return Notification.permission === 'denied' ? 'blocked' : 'off';
}

async function readKey(): Promise<string | null> {
    const { data } = (await readJson('/api/v1/push-key')) as {
        data: { public_key: string | null };
    };
    return data.public_key;
}

async function tellServer(key: string): Promise<void> {
    const subscription = await subscribe(key);
    await writeJson(
        `/api/v1/devices/${storedDeviceId()}/push`,
        subscription.toJSON(),
    );
}

// `again`: ask even when it is known, as somewhere else may have changed it.
async function load(again: boolean): Promise<void> {
    if (busy.value) {
        return;
    }
    const user = useAuth().currentUser.value?.user.id;
    if (user !== owner) {
        owner = user;
        state.value = 'unknown';
    }
    if (!again && state.value !== 'unknown') {
        return;
    }
    const [key, devices, subscription] = await Promise.all([
        readKey(),
        readJson('/api/v1/me/devices') as Promise<{
            data: { id: string; push: boolean }[];
        }>,
        currentSubscription(),
    ]);
    const wanted = devices.data.some(
        (device) => device.id === storedDeviceId() && device.push,
    );
    if (!key) {
        state.value = 'unavailable';
        return;
    }
    const without = withoutSubscription();
    if (without !== 'off' || !wanted) {
        // Left by another user or an ended sign-in.
        await subscription?.unsubscribe();
        state.value = without;
        return;
    }
    if (!subscription || !madeWith(subscription, key)) {
        // The browser ended it, not the user; they said yes before.
        if (Notification.permission !== 'granted') {
            state.value = 'off';
            return;
        }
        await tellServer(key);
    }
    state.value = 'on';
}

// False when the user did not allow it; the state then says what is left.
async function turnOn(): Promise<boolean> {
    if (busy.value) {
        return false;
    }
    busy.value = true;
    try {
        // First of all: an iPhone asks only right after the tap.
        if ((await Notification.requestPermission()) !== 'granted') {
            state.value = withoutSubscription();
            return false;
        }
        const key = await readKey();
        if (!key) {
            state.value = 'unavailable';
            return false;
        }
        await registerDevice();
        await tellServer(key);
        state.value = 'on';
        return true;
    } catch (error) {
        await dropSubscription().catch(() => undefined);
        throw error;
    } finally {
        busy.value = false;
    }
}

async function turnOff(): Promise<void> {
    if (busy.value) {
        return;
    }
    busy.value = true;
    try {
        await writeJson(
            `/api/v1/devices/${storedDeviceId()}/push`,
            {},
            'DELETE',
        );
        await dropSubscription().catch(() => undefined);
        state.value = 'off';
    } finally {
        busy.value = false;
    }
}

export function useNotices() {
    return {
        state: readonly(state),
        busy: readonly(busy),
        load,
        turnOn,
        turnOff,
    };
}
