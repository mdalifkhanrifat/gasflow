import type { BuildingRef, CurrentUser } from '@/composables/useAuth';
import type {
    PeriodMeter,
    Reading,
    ReadingPeriod,
} from '@/pages/readings/readings';
import { allKept, drop, dropAll, keep, kept } from '@/lib/phoneStore';

// What a phone needs to take readings without a connection (D80-7H): who is
// signed in, the meters to read, and the readings not sent yet. The first two
// stay until the user signs out or the reading days are over; unsent readings
// stay until they are sent or the user deletes them. No names of residents
// and no bills.

// The meters of a building in its collecting period, as last seen.
export interface Round {
    user: string;
    building: BuildingRef;
    timezone: string;
    period: ReadingPeriod;
    meters: RoundMeter[];
    // When the server gave it, and how far its clock was from the phone's.
    seen_at: string;
    clock: number;
}

export interface RoundMeter extends PeriodMeter {
    // Why its reading was sent back, and the note it had.
    returned?: { reason: string; note: string };
}

// A reading written down on this phone.
export interface Unsent {
    // Its idempotency key: sent twice it is still one reading.
    id: string;
    user: string;
    organization: string;
    building: BuildingRef;
    period: number;
    placement: number;
    meter: { id: number; number: string };
    flat: string | null;
    reading: string;
    note: string | null;
    taken_at: string;
    photo: Blob | null;
    // The returned reading it takes the place of.
    resubmits: number | null;
    // It was sent and no answer came: the server may have it.
    tried: boolean;
    // The same of what the user wrote before changing it to this.
    earlier?: Pick<Unsent, 'reading' | 'taken_at'>;
    // Its reading on the server, once only the photo is left to send.
    sent: number | null;
    // Why the server did not take it; it waits for the user then.
    refusal: string;
}

// What is being written at a meter, for when the page is cut off: the sign-in
// ends, the app is updated, or the phone closes it to open the camera.
export interface Draft {
    user: string;
    period: number;
    placement: number;
    reading: string;
    note: string;
    photo: Blob | null;
    at: number;
}

const roundKey = (user: string, building: string) => `${user}:${building}`;

const isOver = ({ period, timezone, clock }: Round): boolean =>
    new Date(Date.now() + clock).toLocaleDateString('sv', {
        timeZone: timezone,
    }) > period.reading_days.last;

export async function keepRound(round: Round): Promise<void> {
    await keep('rounds', roundKey(round.user, round.building.id), round);
    // Asks the browser not to clear it when the phone runs out of room.
    await navigator.storage?.persist?.();
}

export async function keptRound(
    user: string,
    building: string,
): Promise<Round | undefined> {
    const round = await kept<Round>('rounds', roundKey(user, building));
    return round && !isOver(round) ? round : undefined;
}

// The round once the server took a reading of it, or only its photo.
export function withTaken(
    round: Round,
    item: Unsent,
    reading?: Reading,
): Round {
    if (
        round.building.id !== item.building.id ||
        round.period.id !== item.period
    ) {
        return round;
    }
    const taken = (meter: RoundMeter): RoundMeter => {
        if (reading) {
            return {
                ...meter,
                state: 'undecided',
                reading: { ...reading, has_photo: !!reading.photo },
            };
        }
        return meter.reading
            ? { ...meter, reading: { ...meter.reading, has_photo: true } }
            : meter;
    };
    return {
        ...round,
        meters: round.meters.map((meter) =>
            meter.placement_id === item.placement ? taken(meter) : meter,
        ),
    };
}

// The same for the one kept here, whichever page is open.
export async function noteTaken(item: Unsent, reading?: Reading) {
    const round = await keptRound(item.user, item.building.id);
    if (round) {
        await keepRound(withTaken(round, item, reading));
    }
}

// There is one, beside who is signed in: it goes with them at sign-out.
export const keepDraft = (draft: Draft) => keep('who', 'draft', draft);
export const dropDraft = () => drop('who', 'draft');

// Only for a while: later the user no longer stands at that meter.
export async function keptDraft(round: Round): Promise<Draft | undefined> {
    const draft = await kept<Draft>('who', 'draft');
    return draft?.user === round.user &&
        draft.period === round.period.id &&
        Math.abs(Date.now() - draft.at) < 3_600_000
        ? draft
        : undefined;
}

// Whether this user is still the one signed in: another tab may have changed that.
export const isRemembered = async (user: string): Promise<boolean> =>
    (await kept<CurrentUser>('who', 'me'))?.user.id === user;

export const dropRound = (user: string, building: string) =>
    drop('rounds', roundKey(user, building));

export async function unsentOf(user: string): Promise<Unsent[]> {
    return (await allKept<Unsent>('unsent'))
        .filter((item) => item.user === user)
        .sort((one, other) => one.taken_at.localeCompare(other.taken_at));
}

// Only for whoever takes readings, and without how to reach them. The rounds
// of anyone else who used this phone go.
export async function rememberUser(signedIn: CurrentUser): Promise<void> {
    const { user } = signedIn;
    if (!signedIn.takes_readings || (user.mfa_required && !user.mfa_enabled)) {
        await forgetWork();
        return;
    }
    for (const round of await allKept<Round>('rounds')) {
        if (round.user !== user.id) {
            await dropRound(round.user, round.building.id);
        }
    }
    await keep('who', 'me', {
        ...signedIn,
        user: { ...user, email: '', phone: null, recovery_codes_left: null },
    });
}

// Who may go on without the server: there must be work left to do.
export async function rememberedUser(): Promise<CurrentUser | undefined> {
    const who = await kept<CurrentUser>('who', 'me');
    if (!who) {
        return undefined;
    }
    const rounds = await allKept<Round>('rounds');
    for (const round of rounds.filter(isOver)) {
        await dropRound(round.user, round.building.id);
    }
    const mine = rounds.some(
        (round) => round.user === who.user.id && !isOver(round),
    );
    if (mine || (await unsentOf(who.user.id)).length) {
        return who;
    }
    await drop('who', 'me');
    return undefined;
}

// Signing out: the unsent readings stay, for their own user.
export async function forgetWork(): Promise<void> {
    await dropAll('who');
    await dropAll('rounds');
}
