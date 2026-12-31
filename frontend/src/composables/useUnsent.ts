import { readonly, ref, shallowReadonly, shallowRef, watch } from 'vue';
import {
    ApiError,
    ApiValidationError,
    readJson,
    writeJson,
} from '@/api/client';
import { loadCurrentUser, useAuth } from '@/composables/useAuth';
import { useLocale } from '@/composables/useLocale';
import { drop, keep } from '@/lib/phoneStore';
import { noteTaken, type Unsent, unsentOf } from '@/lib/phoneWork';
import { periodsUrl, type Reading } from '@/pages/readings/readings';

// The readings of the signed-in user that wait on this phone (D80-7H). Every
// reading is written here first and then sent, one after another: the reading,
// then its photo. One leaves only when the server has it or the user deletes
// it; one the server refuses waits with the reason.
const unsent = shallowRef<readonly Unsent[]>([]);
const sending = ref(false);
// Being sent now, and being changed by the user now: never the same one.
const inFlight = ref('');
let held = '';
let again = false;

type Listener = (item: Unsent, reading?: Reading) => void;
const listeners = new Set<Listener>();

// The server took a reading or, without one, the photo of it.
function onTaken(listener: Listener): () => void {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

function tell(item: Unsent, reading?: Reading): void {
    void noteTaken(item, reading).catch(() => undefined);
    listeners.forEach((listener) => listener(item, reading));
}

const { currentUser, fromPhone } = useAuth();
const userId = () => currentUser.value?.user.id;

async function reload(): Promise<void> {
    const user = userId();
    const found = user ? await unsentOf(user) : [];
    if (user === userId()) {
        unsent.value = found;
    }
}

// Rejects when the phone has no room: then nothing was kept.
async function put(item: Unsent, insteadOf?: string): Promise<void> {
    await keep('unsent', item.id, item, insteadOf);
    await reload();
}

async function discard(item: Unsent): Promise<void> {
    await drop('unsent', item.id);
    await reload();
}

const readingsUrl = (item: Unsent): string =>
    `${periodsUrl(item.building.id)}/${item.period}/readings`;

// Long enough for a photo over a slow connection; without an end one lost
// answer would stop everything behind it.
const patience = () => AbortSignal.timeout(90_000);

const dataOf = (answer: unknown): Reading => (answer as { data: Reading }).data;

async function sendReading(item: Unsent): Promise<Reading> {
    const details = {
        reading: item.reading,
        note: item.note,
        taken_at: item.taken_at,
    };
    if (item.resubmits === null) {
        return dataOf(
            await writeJson(
                readingsUrl(item),
                {
                    ...details,
                    meter_id: item.meter.id,
                    idempotency_key: item.id,
                },
                'POST',
                patience(),
            ),
        );
    }
    const url = `${readingsUrl(item)}/${item.resubmits}`;
    if (item.tried) {
        // Its answer was lost: it may have arrived, and has no key to tell.
        const there = dataOf(await readJson(url, patience()));
        const seconds = (time: string) => Math.floor(Date.parse(time) / 1000);
        if (
            there.status !== 'correction_requested' &&
            Number(there.current_reading) === Number(item.reading) &&
            seconds(there.taken_at) === seconds(item.taken_at)
        ) {
            return there;
        }
    }
    await put({ ...item, tried: true });
    return dataOf(await writeJson(url, details, 'PUT', patience()));
}

async function sendPhoto(
    item: Unsent,
    reading: number,
    photo: Blob,
): Promise<void> {
    const data = new FormData();
    data.set('photo', photo, 'meter.jpg');
    await writeJson(
        `${readingsUrl(item)}/${reading}/photo`,
        data,
        'POST',
        patience(),
    );
}

async function deliver(given: Unsent): Promise<void> {
    let item = given;
    if (item.sent === null) {
        const reading = await sendReading(item);
        item = { ...item, sent: reading.id, refusal: '' };
        if (item.photo) {
            await put(item);
        } else {
            await discard(item);
        }
        tell(item, reading);
    }
    if (item.photo && item.sent !== null) {
        await sendPhoto(item, item.sent, item.photo);
        await discard(item);
        tell(item);
    }
}

// The server's answer to this reading, not to the user, the license or the
// moment: those pass, and the reading is sent again later.
const isRefusal = (error: unknown): error is ApiError =>
    error instanceof ApiError &&
    error.status < 500 &&
    ![401, 408, 419, 423, 429].includes(error.status) &&
    error.reason === null;

async function run(everything: boolean): Promise<void> {
    if (fromPhone.value) {
        await loadCurrentUser();
    }
    await reload();
    const user = userId();
    const done = new Set<string>();
    const next = () =>
        unsent.value.find(
            (item) =>
                !done.has(item.id) &&
                item.id !== held &&
                (everything || !item.refusal) &&
                item.organization ===
                    currentUser.value?.tenancy.organization?.id,
        );
    for (let item = next(); item && user === userId(); item = next()) {
        done.add(item.id);
        inFlight.value = item.id;
        try {
            await deliver(item);
        } catch (error) {
            if (!isRefusal(error)) {
                // The server alone may stumble over one: the others go on.
                if (error instanceof ApiError && error.status === 500) {
                    continue;
                }
                return;
            }
            const now = unsent.value.find(({ id }) => id === item?.id);
            if (now) {
                await put({
                    ...now,
                    refusal:
                        (error instanceof ApiValidationError &&
                            error.firstMessage) ||
                        useLocale().t('round.refused_other'),
                });
            }
        } finally {
            inFlight.value = '';
        }
    }
}

// Sends what waits; `everything` includes what was refused before. One tab
// sends at a time, and a call meanwhile makes it look once more.
async function send(everything = false): Promise<void> {
    if (sending.value) {
        again = true;
        return;
    }
    if (!everything && !navigator.onLine) {
        return;
    }
    sending.value = true;
    try {
        await navigator.locks.request('gasflow.unsent', () => run(everything));
    } catch {
        // They stay here until the next time.
    } finally {
        sending.value = false;
    }
    if (again) {
        again = false;
        await send();
    }
}

// Keeps the one the user is changing from being sent; without one it goes on.
function hold(id?: string): void {
    held = id ?? '';
}

const waits = () => unsent.value.some((item) => !item.refusal);

// At the start, after signing in, when the connection returns, when the app
// is opened again and every minute: a phone may say it is connected while it
// is not.
export function startSending(): void {
    watch(
        userId,
        async () => {
            await reload().catch(() => undefined);
            if (waits()) {
                await send();
            }
        },
        { immediate: true },
    );
    const resume = async () => {
        if (document.visibilityState !== 'visible' || !navigator.onLine) {
            return;
        }
        if (fromPhone.value) {
            await loadCurrentUser().catch(() => undefined);
        }
        if (waits()) {
            await send();
        }
    };
    window.addEventListener('online', () => void resume());
    document.addEventListener('visibilitychange', () => void resume());
    window.setInterval(() => void resume(), 60_000);
}

export function useUnsent() {
    return {
        unsent: shallowReadonly(unsent),
        sending: readonly(sending),
        inFlight: readonly(inFlight),
        put,
        discard,
        send,
        hold,
        onTaken,
    };
}
