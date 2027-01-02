import { clockTime, formatAgo, formatWhen } from '../../../lib/format.ts';
import type { ComparedServer, Server, ServerDrain, TemplateCopy } from '@/types/servers';

const SHOWN_COPIES = 8;

export const plural = (count: number, one: string, many: string): string => `${count} ${count === 1 ? one : many}`;

export function stateBadge(server: Pick<Server, 'state' | 'problemCount'>): { label: string; tone: 'ok' | 'info' | 'warn' | 'fail'; dot: string } {
    switch (server.state) {
        case 'active':
            return { label: 'Active', tone: 'ok', dot: 'bg-ok' };
        case 'preparing':
            return { label: 'Getting ready', tone: 'info', dot: 'bg-info' };
        case 'problem':
            return { label: `Active, ${server.problemCount} ${server.problemCount === 1 ? 'problem' : 'problems'}`, tone: 'warn', dot: 'bg-warn' };
        case 'unreachable':
            return { label: 'Not reachable', tone: 'fail', dot: 'bg-fail' };
        case 'draining':
            return { label: 'Draining', tone: 'info', dot: 'bg-info' };
        case 'empty':
            return { label: 'Empty', tone: 'info', dot: 'bg-info' };
        case 'never':
            return { label: 'No contact yet', tone: 'warn', dot: 'bg-warn' };
    }
}

/** What runs on a server: the awake sandboxes, and the Yak checks of a runner. */
export function usageLine(server: Pick<Server, 'name' | 'awake' | 'awakeCap' | 'reviews'>): string {
    const awake = `${server.awake} of ${server.awakeCap} sandboxes awake`;

    if (server.name === 'local') {
        return awake;
    }

    return `${awake}, ${server.reviews === 0 ? 'no Yak checks' : plural(server.reviews, 'Yak check', 'Yak checks')} running`;
}

/** The heading of one server's slots on the awake sandboxes card. */
export function awakeGroupLabel(server: { name: string; takesThreads: boolean; reviews: number }): string {
    return [
        server.name === 'local' ? 'Main server' : server.name,
        server.reviews === 0 ? null : plural(server.reviews, 'Yak check', 'Yak checks'),
        server.takesThreads ? null : 'takes no new threads',
    ].filter((part) => part !== null).join(' · ');
}

function noAnswer(server: Pick<Server, 'unreachableSince'>, now?: Date): string {
    return server.unreachableSince === null ? 'No answer' : `No answer since ${formatWhen(server.unreachableSince, now)}`;
}

/** The line under a server's name in the list. */
export function listLine(server: Server, now?: Date): string {
    switch (server.state) {
        case 'preparing':
            return server.templates === null || server.templates.total === 0 ? 'There are no templates yet.' : `${server.templates.ready} of ${server.templates.total} templates are ready`;
        case 'problem':
            return server.problem ?? '';
        case 'unreachable':
            return noAnswer(server, now);
        case 'never':
            return 'Yak has never heard from it';
        case 'active':
        case 'draining':
            return usageLine(server);
        case 'empty':
            return 'No sandboxes are left. You can restart or remove it.';
    }
}

/** What a drain of the server does, for the question before it starts. */
export function drainQuestion(sandboxes: number): string {
    if (sandboxes === 0) {
        return 'Running turns and Yak checks finish first. There are no sandboxes to save here now.';
    }

    const [them, thread] = sandboxes === 1 ? ['it', 'Its thread'] : ['them', 'Each thread'];

    return `Running turns and Yak checks finish first. Yak pushes the work of ${plural(sandboxes, 'sandbox', 'sandboxes')} and deletes ${them}. ${thread} gets a new sandbox on another server when it continues. Files that git ignores are lost.`;
}

/** What a drain still waits for or works on, a line each. */
export function drainParts(drain: ServerDrain): string[] {
    return [
        drain.working > 0 ? `${plural(drain.working, 'turn', 'turns')} still ${drain.working === 1 ? 'runs' : 'run'}` : null,
        drain.reviews > 0 ? `${plural(drain.reviews, 'Yak check', 'Yak checks')} still ${drain.reviews === 1 ? 'runs' : 'run'}` : null,
        drain.idle > 0 ? `Yak saves and deletes ${plural(drain.idle, 'idle sandbox', 'idle sandboxes')}` : null,
    ].filter((part) => part !== null);
}

/** The sentence on a server's card. `showProblem` is false where the failed copies on the page are all there is. */
export function cardMessage(server: Server, telemetryEnabled: boolean, showProblem: boolean, now?: Date): string | null {
    switch (server.state) {
        case 'preparing':
            return 'Yak copies the templates one after another.';
        case 'unreachable':
            return `${noAnswer(server, now)}. ${telemetryEnabled ? 'The charts and the log stop there. ' : ''}Yak tries again every few seconds.`;
        case 'never':
            return 'Yak has never heard from this server. Run the full playbook, and read its last lines.';
        default:
            return showProblem ? server.problem : null;
    }
}

/** The right side of a copy's row. */
export function copyWhen(copy: Pick<TemplateCopy, 'state' | 'at'>, now: number = Date.now()): string {
    switch (copy.state) {
        case 'ready':
            return copy.at === null ? 'Ready' : formatAgo(copy.at, now);
        case 'copying': {
            if (copy.at === null) {
                return 'Copying';
            }

            const seconds = Math.max(0, Math.round((now - Date.parse(copy.at)) / 1000));

            return `Copying for ${seconds < 60 ? `${seconds} s` : `${Math.floor(seconds / 60)} min`}`;
        }
        case 'pending':
            return 'Waiting';
        case 'deleting':
            return 'Deleting';
        case 'failed':
            return '';
    }
}

export function failedNote(copy: Pick<TemplateCopy, 'attempts' | 'nextTryAt'>, server: Pick<Server, 'state'>, now: number = Date.now()): string {
    const tried = copy.attempts > 0 ? `Tried ${copy.attempts} ${copy.attempts === 1 ? 'time' : 'times'}. ` : '';

    if (server.state === 'unreachable' || server.state === 'never') {
        return `${tried}Yak tries again when it is back.`;
    }

    const next = copy.nextTryAt !== null && Date.parse(copy.nextTryAt) > now ? `at ${clockTime(copy.nextTryAt)}` : 'soon';

    return `${tried}Yak tries again ${next}.`;
}

export function meterTone(percent: number): string {
    return percent > 90 ? 'bg-fail' : percent >= 75 ? 'bg-warn' : 'bg-ok';
}

/**
 * The part of a long list to show, in the order of the server: every copy that runs, failed, goes away or is in `keep`,
 * then waiting copies and the newest ready ones share the room that is left. `waiting` counts the waiting ones left out.
 */
export function shortList(copies: TemplateCopy[], keep: ReadonlySet<number> = new Set()): { shown: TemplateCopy[]; waiting: number } {
    if (copies.length <= SHOWN_COPIES) {
        return { shown: copies, waiting: 0 };
    }

    const isFixed = (copy: TemplateCopy) => (copy.state !== 'ready' && copy.state !== 'pending') || keep.has(copy.id);
    const room = Math.max(0, SHOWN_COPIES - copies.filter(isFixed).length);
    const waiting = copies.filter((copy) => copy.state === 'pending' && !isFixed(copy));
    const ready = copies.filter((copy) => copy.state === 'ready' && !isFixed(copy)).sort((first, second) => (second.at ?? '').localeCompare(first.at ?? ''));
    // Each kind gets half of the room, and what one does not use goes to the other.
    const waitingRoom = Math.min(waiting.length, Math.max(room - ready.length, Math.floor(room / 2)));
    const picked = new Set([...waiting.slice(0, waitingRoom), ...ready.slice(0, room - waitingRoom)]);

    return { shown: copies.filter((copy) => isFixed(copy) || picked.has(copy)), waiting: waiting.length - waitingRoom };
}

/** Which of places, CPU and memory gave the server its `full` value. */
export function fullestParts({ awake, cap, cpu, memory, full }: Pick<ComparedServer, 'awake' | 'cap' | 'cpu' | 'memory' | 'full'>): { places: boolean; cpu: boolean; memory: boolean } {
    return {
        places: full !== null && Math.round((awake / Math.max(1, cap)) * 100) === full,
        cpu: full !== null && cpu === full,
        memory: full !== null && memory === full,
    };
}
