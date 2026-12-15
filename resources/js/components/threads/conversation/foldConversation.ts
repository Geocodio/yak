import type { ActivityCounts } from '@/types/tasks';
import type { ThreadRunSummary } from '@/types/threads';
import { describeCounts } from '../../tasks/groupActivity.ts';
import type { ConversationItem } from './conversationItem';
import type { ConversationEntry } from './mergeConversation';
import { runOfReply } from './runOfReply.ts';

type Run = Pick<ThreadRunSummary, 'runId' | 'afterSequence' | 'isActive' | 'durationSeconds'>;

/** Events the person saw arrive: everything after `after`, up to and with `until`. */
export type WatchedRange = { after: number; until: number };

export type FoldOptions = {
    /** The newest event the person had read when this visit began; null on a first visit, which folds nothing. */
    lastReadSequence: number | null;
    /** The items the person opened, or that the address names. */
    openKeys: ReadonlySet<string>;
    /** The newest reply, which keeps its conclusion on screen. */
    newestReplyKey: string | null;
    /** The reply to the newest request, when later turns replied after it; it keeps its conclusion too. */
    requestReplyKey?: string | null;
    runs?: ReadonlyArray<Run>;
    /** The turns the person watched: their steps stay one line while the turn runs and after it ends. */
    watched?: ReadonlyArray<WatchedRange>;
    isWorking?: boolean;
    /** Items that stay as they are, such as the card of a helper that still runs. */
    keepShown?: ReadonlySet<string>;
};

/** A reply shorter than this is always shown whole. */
const FOLD_FROM_CHARACTERS = 900;

const isStep = (item: ConversationItem): boolean => item.kind === 'tools' || item.kind === 'edits' || item.kind === 'agent';
const isReply = (item: ConversationItem): boolean => item.kind === 'text' || item.kind === 'result';
const isLongReply = (item: ConversationItem): boolean => isReply(item) && (item.text ?? '').length >= FOLD_FROM_CHARACTERS;
const isShortText = (item: ConversationItem): boolean => item.kind === 'text' && !isLongReply(item) && item.summary === undefined && item.workSummary === undefined && item.cutOff !== true;
const lastIndexWhere = <T,>(list: ReadonlyArray<T>, test: (value: T) => boolean): number => list.reduce((found, value, index) => (test(value) ? index : found), -1);
const runKeyOf = (runs: ReadonlyArray<Run>, sequence: number): string => runOfReply(runs as ThreadRunSummary[], sequence)?.runId ?? 'next';

/**
 * Folds what the person has already seen, so a long thread reads as its requests and answers:
 * - the steps of a turn, with the short words between them, become one `steps` item; the words that end the turn stay;
 * - the newest reply and the reply to the newest request keep their conclusion, an older long reply becomes one line;
 * - briefs sent together, and a report with the line about it, become one row.
 * Nothing after the read position folds, except the steps of a turn the person watches: they are one line with the live
 * step. People, comments, decisions, questions, reports and stopped replies never fold.
 * An item keeps its key and the sequence of its first event, so everything placed by sequence keeps its place.
 */
export function foldConversation(entries: ConversationEntry[], options: FoldOptions): ConversationEntry[] {
    const { lastReadSequence, openKeys, newestReplyKey, requestReplyKey = null, runs = [], watched = [], isWorking = false, keepShown } = options;
    const isRead = (sequence: number): boolean => lastReadSequence !== null && sequence <= lastReadSequence;
    const modeOf = (sequence: number): 'watched' | 'read' | 'new' =>
        watched.some((range) => sequence > range.after && sequence <= range.until) ? 'watched' : isRead(sequence) ? 'read' : 'new';
    const folded: ConversationEntry[] = [];
    let stretch: ConversationItem[] = [];
    let stretchKey = '';

    const closeStretch = (next?: ConversationEntry): void => {
        const nextAt = next?.type === 'person' ? next.message.sentAt : next?.item.at;
        const isAnswered = next?.type === 'event' && isReply(next.item) && stretchKey.endsWith(`:${runKeyOf(runs, next.item.sequence)}`);
        folded.push(...foldStretch(stretch, { isRead: stretchKey.startsWith('read'), isAnswered, nextAt, openKeys }).map((item): ConversationEntry => ({ type: 'event', item })));
        stretch = [];
    };

    joinStackLines(entries).forEach((entry) => {
        if (entry.type === 'event' && (isStep(entry.item) || entry.item.kind === 'thinking' || isShortText(entry.item)) && !keepShown?.has(entry.item.key)) {
            const mode = modeOf(entry.item.sequence);

            if (mode !== 'new') {
                const key = `${mode}:${runKeyOf(runs, entry.item.sequence)}`;

                if (key !== stretchKey) {
                    closeStretch(entry);
                }

                stretchKey = key;
                stretch.push(entry.item);

                return;
            }
        }

        closeStretch(entry);

        if (entry.type === 'event' && isLongReply(entry.item) && isRead(entry.item.sequence)) {
            const { item } = entry;
            const isKept = item.key === newestReplyKey || item.key === requestReplyKey;
            folded.push({ type: 'event', item: { ...item, fold: isKept ? 'conclusion' : 'line', ...(openKeys.has(item.key) ? { isOpen: true } : {}) } });

            return;
        }

        folded.push(entry);
    });
    closeStretch();

    return markLive(withRunDurations(folded, runs), runs, isWorking, modeOf);
}

/** One stretch of steps and short words of one turn, as its line and the words that end it; `isAnswered` when a long reply comes right after it. */
function foldStretch(stretch: ConversationItem[], { isRead, isAnswered, nextAt, openKeys }: { isRead: boolean; isAnswered: boolean; nextAt: string | undefined; openKeys: ReadonlySet<string> }): ConversationItem[] {
    const first = stretch.findIndex((item) => isStep(item) || (isRead && item.kind === 'thinking'));

    if (first === -1) {
        return stretch;
    }

    const lead = stretch.slice(0, first);
    const body = stretch.slice(first);
    const last = isAnswered ? undefined : body.filter((item) => item.kind === 'text').at(-1);
    const steps = body.filter((item) => item !== last);
    // The words before the first step fold once read. They stay while the person watches, and when they are the turn's only words.
    const isLeadFolded = isRead && (isAnswered || last !== undefined);
    const members = isLeadFolded ? [...lead, ...steps] : steps;
    const key = `steps:${members[0].key}`;
    const startedAt = members[0].at;
    const endedAt = last?.at ?? nextAt;
    const stepCount = members.reduce((count, member) => count + stepsIn(member), 0);

    return [
        ...(isLeadFolded ? [] : lead),
        {
            kind: 'steps',
            key,
            sequence: members[0].sequence,
            role: 'assistant',
            ...(startedAt === undefined ? {} : { at: startedAt }),
            text: describeSteps(members),
            members,
            stepCount,
            ...(startedAt === undefined || endedAt === undefined ? {} : { durationSeconds: Math.max(0, Math.round((Date.parse(endedAt) - Date.parse(startedAt)) / 1000)) }),
            ...(openKeys.has(key) || members.some((member) => openKeys.has(member.key)) ? { isOpen: true } : {}),
        },
        ...(last === undefined ? [] : [last]),
    ];
}

function stepsIn(item: ConversationItem): number {
    return item.kind === 'tools' ? (item.steps?.length ?? 0) : item.kind === 'edits' ? (item.editCount ?? item.files?.length ?? 1) : item.kind === 'agent' ? 1 : 0;
}

/** "Edited 5 files, ran 12 commands, read 9 files": the changes first, then how Yak got there. */
function describeSteps(members: ConversationItem[]): string {
    const counts: ActivityCounts = { command: 0, read: 0, edit: 0, search: 0, fetch: 0, thinking: 0 };
    const files = new Set(members.flatMap((member) => member.files ?? []));
    const helpers = members.filter((member) => member.kind === 'agent').length;
    members.flatMap((member) => member.steps ?? []).forEach((step) => {
        counts[step.category] += 1;
    });
    const parts = [
        files.size > 0 ? `edited ${files.size} ${files.size === 1 ? 'file' : 'files'}` : '',
        describeCounts(counts).replace(/^./, (letter) => letter.toLowerCase()),
        helpers > 0 ? `asked ${helpers} ${helpers === 1 ? 'helper' : 'helpers'}` : '',
    ].filter((part) => part !== '');

    return parts.length === 0 ? 'Thought it through' : parts.join(', ').replace(/^./, (letter) => letter.toUpperCase());
}

/** A turn with one line shows the time the turn took, which also counts the time before its first step. */
function withRunDurations(entries: ConversationEntry[], runs: ReadonlyArray<Run>): ConversationEntry[] {
    const lines = new Map<string, number>();
    const keyOf = (entry: ConversationEntry): string | null => (entry.type === 'event' && entry.item.kind === 'steps' ? runKeyOf(runs, entry.item.sequence) : null);
    entries.forEach((entry) => {
        const key = keyOf(entry);

        if (key !== null) {
            lines.set(key, (lines.get(key) ?? 0) + 1);
        }
    });

    return entries.map((entry) => {
        const key = keyOf(entry);
        const run = key === null || lines.get(key) !== 1 ? undefined : runs.find((candidate) => candidate.runId === key && !candidate.isActive);

        return run === undefined || entry.type !== 'event' ? entry : { type: 'event', item: { ...entry.item, durationSeconds: run.durationSeconds } };
    });
}

/** Marks the line of the steps that run now: the last one, with at most its own short words and waiting messages after it. */
function markLive(entries: ConversationEntry[], runs: ReadonlyArray<Run>, isWorking: boolean, modeOf: (sequence: number) => string): ConversationEntry[] {
    const at = isWorking ? lastIndexWhere(entries, (entry) => !(entry.type === 'person' ? entry.pending : isShortText(entry.item))) : -1;
    const entry = entries[at];

    if (entry === undefined || entry.type !== 'event' || entry.item.kind !== 'steps' || modeOf(entry.item.sequence) !== 'watched' || runs.some((run) => !run.isActive && entry.item.sequence <= run.afterSequence)) {
        return entries;
    }

    const next = entries[at + 1];
    const isWriting = next?.type === 'event' && next.item.streaming === true;

    const live: ConversationEntry = { type: 'event', item: { ...entry.item, isLive: true, ...(isWriting ? { isWriting: true } : {}) } };
    // The live line is the last row of the turn, so the newest words sit above it and a finished-looking reply never ends
    // the thread while Yak works; queued messages of people stay below it.
    const words = entries.slice(at + 1).filter((candidate) => candidate.type === 'event');
    const queued = entries.slice(at + 1).filter((candidate) => candidate.type === 'person');

    return [...entries.slice(0, at), ...words, live, ...queued];
}

/** Joins the briefs Yak sent together into one row, and puts the line about a report on the report's own row. */
function joinStackLines(entries: ConversationEntry[]): ConversationEntry[] {
    const joined: ConversationEntry[] = [];
    let briefsAt: number | null = null;
    const reportsAt = new Map<string, number>();

    entries.forEach((entry) => {
        const message = entry.type === 'event' && entry.item.kind === 'stackMessage' ? entry.item.stackMessages?.[0] : undefined;
        const addTo = (index: number): void => {
            const target = joined[index];

            if (target.type === 'event' && message !== undefined) {
                joined[index] = { type: 'event', item: { ...target.item, stackMessages: [...(target.item.stackMessages ?? []), message] } };
            }
        };

        if (message?.kind === 'brief' && message.direction === 'sent') {
            if (briefsAt !== null) {
                addTo(briefsAt);

                return;
            }

            briefsAt = joined.length;
        } else if (message !== undefined && (message.kind === 'result' || message.kind === 'failure') && reportsAt.has(message.threadId)) {
            addTo(reportsAt.get(message.threadId)!);
            reportsAt.delete(message.threadId);

            return;
        } else if (!(entry.type === 'event' && (entry.item.kind === 'child' || isStep(entry.item)))) {
            briefsAt = null;
        }

        if (entry.type === 'event' && entry.item.kind === 'childResult' && entry.item.childResult !== undefined) {
            reportsAt.set(entry.item.childResult.childThreadId, joined.length);
        }

        joined.push(entry);
    });

    return joined;
}

/** The newest reply, and the last reply of the turn that the newest request started. */
export function newestReplies(entries: ConversationEntry[], runs: ReadonlyArray<Run>): { newestReplyKey: string | null; requestReplyKey: string | null } {
    const requestAt = lastIndexWhere(entries, (entry) => entry.type === 'person' && !entry.pending);
    const after = entries.slice(requestAt + 1).flatMap((entry) => (entry.type === 'event' ? [entry.item] : []));
    const run = after.length === 0 ? null : runKeyOf(runs, after[0].sequence);
    const newest = entries.filter((entry) => entry.type === 'event' && isReply(entry.item)).at(-1);

    return {
        newestReplyKey: newest?.type === 'event' ? newest.item.key : null,
        requestReplyKey: after.filter((item) => isReply(item) && runKeyOf(runs, item.sequence) === run).at(-1)?.key ?? null,
    };
}

/**
 * The stretches of events the person watches. One opens when a turn runs while the thread is on screen; `leftAt`, the
 * newest event the person had seen when they left the tab, closes it. Returns the same list while nothing changed.
 */
export function nextWatched(ranges: WatchedRange[], { isWorking, lastEndedSequence, leftAt }: { isWorking: boolean; lastEndedSequence: number; leftAt: number | null }): WatchedRange[] {
    const last = ranges.at(-1);
    const isOpen = last?.until === Infinity;
    const kept = last !== undefined && isOpen && leftAt !== null ? [...ranges.slice(0, -1), { after: last.after, until: leftAt }] : ranges;

    return isWorking && (!isOpen || leftAt !== null) ? [...kept, { after: lastEndedSequence, until: Infinity }] : kept;
}

/** The item an address fragment names, so a link to a folded message or helper opens what holds it; null when it names something else. `helpers` gives the element id of each helper's card. */
export function keyOfFragment(fragment: string, helpers: ReadonlyArray<{ cardId: string; toolUseId: string | null }> = []): string | null {
    if (fragment.startsWith('message-')) {
        return fragment.slice('message-'.length);
    }

    const helper = helpers.find((candidate) => candidate.toolUseId !== null && candidate.cardId === fragment);

    return helper === undefined ? null : `agent:${helper.toolUseId}`;
}

const VOID_ELEMENTS = new Set(['area', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr']);
const ENTITIES: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', '#39': "'", '#039': "'", nbsp: ' ' };

/** The words of rendered markdown, on one line. */
export function plainText(html: string): string {
    return html
        .replace(/<[^>]*>/g, ' ')
        .replace(/&(amp|lt|gt|quot|#0?39|nbsp);/g, (_, name: string) => ENTITIES[name])
        .replace(/\s+/g, ' ')
        .replace(/ ([.,;:!?)])/g, '$1')
        .trim();
}

/** The top-level blocks of rendered markdown, each with the whitespace after it; null when the markup is not balanced. */
function topLevelBlocks(html: string): string[] | null {
    const blocks: string[] = [];
    const open: string[] = [];
    let start = 0;

    for (const tag of html.matchAll(/<(\/?)([a-z][a-z0-9-]*)\b[^>]*>\s*/gi)) {
        const name = tag[2].toLowerCase();

        if (tag[1] === '/') {
            if (open.pop() !== name) {
                return null;
            }
        } else if (!VOID_ELEMENTS.has(name)) {
            open.push(name);
        }

        if (open.length === 0) {
            const end = tag.index + tag[0].length;
            blocks.push(html.slice(start, end));
            start = end;
        }
    }

    return open.length === 0 && start === html.length ? blocks : null;
}

/** A first paragraph shorter than this, such as "Done.", says too little on its own. */
const CONCLUSION_FROM_CHARACTERS = 20;
/** Fewer hidden characters than this are not worth a click. */
const REST_FROM_CHARACTERS = 200;

/**
 * Splits a rendered reply after its conclusion: the headings it opens with and its first paragraph, with the next block
 * when that paragraph is very short or leads into it. Null when there is nothing worth hiding.
 */
export function splitReply(html: string): { conclusion: string; rest: string } | null {
    const blocks = topLevelBlocks(html);

    if (blocks === null) {
        return null;
    }

    let end = blocks.findIndex((block) => !/^\s*<(h[1-6]|hr)\b/i.test(block)) + 1;

    if (end === 0) {
        return null;
    }

    const opening = plainText(blocks[end - 1]);

    if (opening.length < CONCLUSION_FROM_CHARACTERS || opening.endsWith(':')) {
        end += 1;
    }

    const rest = blocks.slice(end).join('');

    return plainText(rest).length < REST_FROM_CHARACTERS ? null : { conclusion: blocks.slice(0, end).join(''), rest };
}

/** The sentence a folded reply shows on its line: the first words after its headings. */
export function replyLine(item: Pick<ConversationItem, 'html' | 'text'>): string {
    const blocks = item.html === undefined ? null : topLevelBlocks(item.html);
    const block = blocks?.find((candidate) => !/^\s*<(h[1-6]|hr)\b/i.test(candidate)) ?? blocks?.[0];

    return (block === undefined ? (item.text ?? '') : plainText(block)).trim().slice(0, 240);
}
