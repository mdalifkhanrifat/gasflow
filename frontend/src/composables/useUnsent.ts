import { readonly, ref, shallowReadonly, shallowRef, watch } from 'vue';
import {
    ApiError,
    ApiValidationError,
    readJson,
    writeJson,
} from '@/api/client';
import { loadCurrentUser, useAuth } from '@/composables/useAuth';
import { useLocale } from '@/composables/useLocale';
import { formatNumber } from '@/lib/format';
import { drop, keep, replace } from '@/lib/phoneStore';
import {
    isRemembered,
    noteTaken,
    type Unsent,
    unsentOf,
} from '@/lib/phoneWork';
import {
    type PeriodMeter,
    periodsUrl,
    type Reading,
} from '@/pages/readings/readings';

// The readings of the signed-in user that wait on this phone (D80-7H). Every
// reading is written here first and then sent, one after another: the reading,
// then its photo. One leaves only when the server has it or the user deletes
// it; one the server refuses waits with the reason.
const unsent = shallowRef<readonly Unsent[]>([]);
const sending = ref(false);
// Being sent now, and being changed by the user now: never the same one, in
// whichever tab, which a lock on each sees to.
const inFlight = ref('');
let held = '';
let release = (): void => undefined;
let again = false;

type Listener = (item: Unsent, reading?: Reading) => void;
const listeners = new Set<Listener>();

// The server took a reading or, without one, the photo of it.
function onTaken(listener: Listener): () => void {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

// The other tabs show the same: something changed here, or was taken.
const tabs = new BroadcastChannel('gasflow.unsent');
tabs.onmessage = ({
    data,
}: MessageEvent<{ item: Unsent; reading?: Reading } | null>) => {
    void reload().catch(() => undefined);
    if (data) {
        listeners.forEach((listener) => listener(data.item, data.reading));
    }
};

async function changed(): Promise<void> {
    tabs.postMessage(null);
    await reload();
}

function tell(item: Unsent, reading?: Reading): void {
    void noteTaken(item, reading).catch(() => undefined);
    listeners.forEach((listener) => listener(item, reading));
    tabs.postMessage({ item: { ...item, photo: null }, reading });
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
    await changed();
}

async function discard(item: Unsent): Promise<void> {
    await drop('unsent', item.id);
    await changed();
}

// Writes down how far sending is; false when the user changed or deleted it in
// another tab. On a full phone sending goes on without: that makes room.
async function mark(item: Unsent): Promise<boolean> {
    const there = await replace('unsent', item.id, item).catch(() => true);
    await changed();
    return there;
}

const readingsUrl = (item: Unsent): string =>
    `${periodsUrl(item.building.id)}/${item.period}/readings`;

// Long enough for a photo over a slow connection; without an end one lost
// answer would stop everything behind it.
const patience = () => AbortSignal.timeout(90_000);

const dataOf = (answer: unknown): Reading => (answer as { data: Reading }).data;

// Not taken, for a reason this phone found itself.
class Refused extends Error {}

// The reading of its meter as the server has it.
async function onServer(item: Unsent): Promise<Reading | undefined> {
    let id = item.resubmits;
    if (id === null) {
        const number = encodeURIComponent(item.meter.number);
        const { data } = (await readJson(
            `${periodsUrl(item.building.id)}/${item.period}/meters?per_page=100&search=${number}`,
            patience(),
        )) as { data: PeriodMeter[] };
        id =
            data.find(({ meter }) => meter.id === item.meter.id)?.reading?.id ??
            null;
    }
    return id === null
        ? undefined
        : dataOf(await readJson(`${readingsUrl(item)}/${id}`, patience()));
}

const seconds = (time: string) => Math.floor(Date.parse(time) / 1000);

// What was sent before without an answer, when it did arrive. Changed since,
// it can only be corrected by whoever reviews it.
async function arrivedBefore(item: Unsent): Promise<Reading | undefined> {
    const before = item.tried ? item : item.earlier;
    // Sent again with the same key it is the same reading: no need to ask.
    if (!before || (item.tried && item.resubmits === null)) {
        return undefined;
    }
    const there = await onServer(item);
    if (
        !there ||
        there.status === 'correction_requested' ||
        Number(there.current_reading) !== Number(before.reading) ||
        seconds(there.taken_at) !== seconds(before.taken_at)
    ) {
        return undefined;
    }
    if (
        Number(there.current_reading) !== Number(item.reading) ||
        there.note !== item.note
    ) {
        tell(item, there);
        const { t, locale } = useLocale();
        throw new Refused(
            t('round.arrived').replace(
                '{reading}',
                formatNumber(Number(there.current_reading), locale.value, 6),
            ),
        );
    }
    return there;
}

// Undefined when it is no longer to be sent.
async function sendReading(item: Unsent): Promise<Reading | undefined> {
    const there = await arrivedBefore(item);
    if (there) {
        return there;
    }
    if (!(await mark({ ...item, tried: true }))) {
        return undefined;
    }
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
    return dataOf(
        await writeJson(
            `${readingsUrl(item)}/${item.resubmits}`,
            details,
            'PUT',
            patience(),
        ),
    );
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
        if (!reading) {
            return;
        }
        item = { ...item, sent: reading.id, refusal: '' };
        tell(item, reading);
        if (!item.photo) {
            await discard(item);
        } else if (!(await mark(item))) {
            return;
        }
    }
    if (item.photo && item.sent !== null) {
        await sendPhoto(item, item.sent, item.photo);
        await discard(item);
        tell(item);
    }
}

// The server's answer to this reading, not to the user, the license or the
// moment: those pass, and the reading is sent again later.
const isRefusal = (error: unknown): boolean =>
    error instanceof Refused ||
    (error instanceof ApiError &&
        error.status < 500 &&
        ![401, 408, 419, 423, 429].includes(error.status) &&
        error.reason === null);

function reasonOf(error: unknown): string {
    const said =
        error instanceof ApiValidationError
            ? error.firstMessage
            : error instanceof Refused && error.message;
    return said || useLocale().t('round.refused_other');
}

// Nobody's reading goes out in the name of somebody else who signed in in
// another tab since: this one then starts again as theirs.
async function checkUser(): Promise<void> {
    const user = userId();
    if (!fromPhone.value && user && (await isRemembered(user))) {
        return;
    }
    await loadCurrentUser();
    if (user && userId() && user !== userId()) {
        window.location.reload();
    }
}

const lockOf = (id: string): string => `gasflow.unsent.${id}`;

async function run(everything: boolean): Promise<void> {
    await checkUser();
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
            const sent = item;
            await navigator.locks.request(
                lockOf(sent.id),
                { ifAvailable: true },
                async (free) => {
                    if (free) {
                        await deliver(sent);
                    }
                },
            );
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
                await mark({ ...now, tried: false, refusal: reasonOf(error) });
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
    release();
    release = () => undefined;
    held = id ?? '';
    if (id) {
        void navigator.locks.request(
            lockOf(id),
            () =>
                new Promise<void>((resolve) => {
                    if (held === id) {
                        release = resolve;
                    } else {
                        resolve();
                    }
                }),
        );
    }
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
