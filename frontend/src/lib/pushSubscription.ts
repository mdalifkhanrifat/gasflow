// The browser's side of notices on the phone: one subscription per
// installation, whoever is signed in. useNotices() tells the server of it.

export const canReceive = (): boolean =>
    window.isSecureContext &&
    'serviceWorker' in navigator &&
    'PushManager' in window &&
    'Notification' in window;

export async function currentSubscription(): Promise<PushSubscription | null> {
    if (!canReceive()) {
        return null;
    }
    const worker = await navigator.serviceWorker.getRegistration();
    return (await worker?.pushManager.getSubscription()) ?? null;
}

// Ends it at the push service too: the server hears so when it sends next.
export async function dropSubscription(): Promise<void> {
    await (await currentSubscription())?.unsubscribe();
}

function bytes(key: string): Uint8Array<ArrayBuffer> {
    const text = atob(key.replaceAll('-', '+').replaceAll('_', '/'));
    return Uint8Array.from(text, (character) => character.charCodeAt(0));
}

// Whether it was made with this key; the server can send to no other.
export function madeWith(subscription: PushSubscription, key: string): boolean {
    const used = subscription.options.applicationServerKey;
    const wanted = bytes(key);
    return (
        !!used &&
        used.byteLength === wanted.length &&
        new Uint8Array(used).every((byte, index) => byte === wanted[index])
    );
}

export async function subscribe(key: string): Promise<PushSubscription> {
    // On the very first visit the service worker is still being installed.
    const worker = await Promise.race([
        navigator.serviceWorker.ready,
        new Promise<never>((_, reject) => {
            setTimeout(() => reject(new Error('No service worker')), 10_000);
        }),
    ]);
    const old = await worker.pushManager.getSubscription();
    if (old && !madeWith(old, key)) {
        await old.unsubscribe();
    }
    return await worker.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: bytes(key),
    });
}
