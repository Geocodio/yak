import { formatSeconds } from '../../../lib/formatSeconds.ts';
import type { WaitingForPlace } from '@/types/redesign';
import type { ThreadWaiting } from '@/types/threads';

type Slot = ThreadWaiting['slots'][number];
type Place = Pick<WaitingForPlace, 'place' | 'total' | 'isNext'>;

const SAVED = 'Your message is saved.';

function ordinal(place: number): string {
    const rest = place % 100;

    return rest >= 11 && rest <= 13 ? `${place}th` : `${place}${{ 1: 'st', 2: 'nd', 3: 'rd' }[place % 10] ?? 'th'}`;
}

function minutes(count: number): string {
    return count === 1 ? '1 minute' : `${count} minutes`;
}

/** Minutes until a paused sandbox may be stopped for a waiting thread; 0 when it may be stopped now, also without a recorded activity. */
export function minutesLeft(slot: Slot, grace: number): number {
    return slot.idleMinutes === null ? 0 : Math.max(0, grace - slot.idleMinutes);
}

/** The rows of the card: the sandbox that frees first is on top, then the running threads, longest first. A full share lists only the sandboxes that count toward it. */
export function waitingRows(waiting: ThreadWaiting): Slot[] {
    const slots = waiting.ownSlotsCap === null ? waiting.slots : waiting.slots.filter((slot) => slot.isOfOwner);
    const paused = slots.filter((slot) => slot.state === 'paused').sort((one, other) => minutesLeft(one, waiting.idleGraceMinutes) - minutesLeft(other, waiting.idleGraceMinutes));
    const running = slots.filter((slot) => slot.state === 'running').sort((one, other) => (other.runningSeconds ?? 0) - (one.runningSeconds ?? 0));

    return [...paused, ...running];
}

export function rowState(slot: Slot, grace: number): string {
    if (slot.state === 'running') {
        return slot.runningSeconds === null ? 'running' : `running for ${formatSeconds(slot.runningSeconds)}`;
    }

    const left = minutesLeft(slot, grace);

    return left === 0 ? 'frees now' : `frees in about ${left}m`;
}

function isOwnShare(waiting: ThreadWaiting): boolean {
    return waiting.slots.some((slot) => slot.isOfOwner && slot.isMine);
}

/** When the thread starts, read from the idle time of the paused sandboxes. */
function startEstimate(waiting: ThreadWaiting, isNext: boolean): string {
    const isLowOnMemory = waiting.reason === 'memory_floor';

    if (!isLowOnMemory && waiting.slots.length < waiting.awakeCap) {
        return isNext ? 'A sandbox is free. Starts within a minute.' : 'A sandbox is free, and the first in line starts within a minute.';
    }

    const memory = isLowOnMemory ? 'The server is low on memory, so one sandbox must stop first. ' : '';
    const first = waitingRows(waiting)[0];

    if (first?.state !== 'paused') {
        return `${memory}Every awake sandbox is running a turn, so there is no time to give yet.`;
    }

    const left = minutesLeft(first, waiting.idleGraceMinutes);
    const when = left === 0 ? 'within a minute' : `in about ${minutes(left)}`;

    return `${memory}${isNext ? 'Starts' : 'The first sandbox frees'} ${when}.`;
}

/** The two lines at the top of the card and the count at its foot. `place` is null while the page knows no place in the line. */
export function waitingText(waiting: ThreadWaiting, kind: string, place: Place | null): { title: string | null; detail: string; count: string } {
    const isAccount = kind === 'waiting_for_account';
    const number = isAccount ? waiting.position : (place?.place ?? null);
    const inLine = number === null ? null : number === 1 ? 'Next in line' : `${ordinal(number)} in line`;

    if (isAccount) {
        const account = /account$/i.test(waiting.accountName) ? waiting.accountName : `the ${waiting.accountName} account`;

        return {
            title: inLine && `${inLine} for ${account}`,
            detail: `It runs at most ${waiting.turnsLimit} ${waiting.turnsLimit === 1 ? 'turn' : 'turns'} at once, so this thread starts when a place is free. ${SAVED}`,
            count: `${waiting.turnsRunning} of ${waiting.turnsLimit} turns running`,
        };
    }

    const title = inLine && `${inLine} for a sandbox`;

    if (waiting.ownSlotsCap !== null) {
        const [who, whose, those] = isOwnShare(waiting) ? ['You use', 'your', 'yours'] : ['The owner of this thread uses', 'their', 'theirs'];
        const used = waiting.ownSlotsUsed ?? 0;

        return {
            title,
            detail: `${who} ${used} of ${whose} ${waiting.ownSlotsCap} sandboxes. This thread starts when one of ${those} is idle for ${minutes(waiting.idleGraceMinutes)}. ${SAVED}`,
            count: `${used} of ${whose} ${waiting.ownSlotsCap} sandboxes awake`,
        };
    }

    const awake = waiting.slots.length;
    const others = place !== null && !place.isNext && place.total > 1 ? `${place.total} threads wait. ` : '';

    const servers = waiting.servers === undefined ? '' : ` on ${waiting.servers} servers`;

    return {
        title,
        detail: `${others}${startEstimate(waiting, place?.isNext ?? true)} ${SAVED}`,
        count: `${awake} of ${Math.max(waiting.awakeCap, awake)} sandboxes awake${servers}`,
    };
}
