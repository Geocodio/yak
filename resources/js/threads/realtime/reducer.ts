import type {
    ThreadEventEnvelope,
    ThreadEventPointer,
    ThreadEventState,
    TranscriptEntry,
} from '../../types/thread-events';

export type EventAction =
    | { kind: 'events'; events: ThreadEventEnvelope[]; latestSequence?: number }
    | { kind: 'connection'; connection: ThreadEventState['connection'] }
    | { kind: 'reset'; state?: Partial<ThreadEventState> };

export function initialEventState(): ThreadEventState {
    return {
        entries: [],
        streamingBlocks: {},
        turn: null,
        turnStartSequence: null,
        thread: null,
        questionOpen: null,
        children: {},
        childResults: [],
        stackMessages: [],
        actions: [],
        comments: [],
        decisions: [],
        armedMerges: [],
        limitCards: [],
        separateThreads: [],
        endedAllowances: [],
        autoModeOff: [],
        claudeBack: [],
        setup: [],
        repositories: {},
        apiRequestCards: {},
        agents: {},
        agentEntries: {},
        notesVersion: 0,
        apiRequestsVersion: 0,
        diffVersion: 0,
        holdVersion: 0,
        connection: 'connecting',
        lastSequence: 0,
    };
}

/** Where a catch-up must start when `incoming` skips past the next expected sequence. */
export function findGap(
    state: ThreadEventState,
    incoming: ThreadEventEnvelope | ThreadEventPointer,
): { fromAfter: number } | null {
    return incoming.sequence > state.lastSequence + 1 ? { fromAfter: state.lastSequence } : null;
}

/**
 * What one call of `reduceEvents` made itself. It may add to its own lists in place, so a long history does not copy the
 * whole list for every event. `blocks` holds the place of each block among the entries, read when first needed.
 */
type Batch = { lists: Set<unknown>; blocks: Map<string, number> | null; onAppend?: (event: ThreadEventEnvelope) => void };

function append<T>(list: T[], item: T, batch: Batch): T[] {
    if (batch.lists.has(list)) {
        list.push(item);

        return list;
    }

    const copy = [...list, item];
    batch.lists.add(copy);

    return copy;
}

function blockPlaces(entries: TranscriptEntry[], batch: Batch): Map<string, number> {
    if (batch.blocks === null) {
        batch.blocks = new Map();
        entries.forEach((entry, index) => rememberBlock(entry, index, batch));
    }

    return batch.blocks;
}

/** The first entry of a block keeps its place. */
function rememberBlock(entry: TranscriptEntry, index: number, batch: Batch): void {
    const key = entry.role === 'assistant' ? blockKeyOf(entry) : null;

    if (key !== null && batch.blocks !== null && !batch.blocks.has(key)) {
        batch.blocks.set(key, index);
    }
}

function appendEntry(state: ThreadEventState, entry: TranscriptEntry, event: ThreadEventEnvelope, batch: Batch): TranscriptEntry[] {
    rememberBlock(entry, state.entries.length, batch);
    batch.onAppend?.(event);

    return append(state.entries, entry, batch);
}

function blockKeyOf(entry: Extract<TranscriptEntry, { role: 'assistant' }>): string | null {
    return entry.blockIndex === undefined ? null : `${entry.messageId}:${entry.blockIndex}`;
}

/** A catch-up skipped events, so any block still open may have missed chunks. */
function markBlocksUnseen(state: ThreadEventState): ThreadEventState {
    return { ...state, streamingBlocks: Object.fromEntries(Object.entries(state.streamingBlocks).map(([key, block]) => [key, { ...block, seen: false }])) };
}

function applyEvent(state: ThreadEventState, event: ThreadEventEnvelope, batch: Batch): ThreadEventState {
    const next = { ...state, lastSequence: event.sequence };

    switch (event.type) {
        case 'delta': {
            const data = event.data as ThreadEventEnvelope<'delta'>['data'];
            // A tail the runner held back can follow the block's final entry; the entry already holds it.
            if (blockPlaces(state.entries, batch).has(data.blockKey)) {
                return next;
            }

            const known = state.streamingBlocks[data.blockKey];
            // A block is shown only when every chunk of it arrived in order from its start.
            const isContiguous = data.offset === (known?.text.length ?? 0);
            const block = { kind: data.kind, text: (known?.text ?? '') + data.text, seen: (known?.seen ?? true) && isContiguous, startedAt: known?.startedAt ?? data.startedAt ?? event.createdAt };

            return { ...next, streamingBlocks: { ...state.streamingBlocks, [data.blockKey]: block } };
        }
        case 'entry': {
            const entry = event.data as ThreadEventEnvelope<'entry'>['data'];

            // An agent's own steps show in its conversation, not in Claude's transcript.
            if (entry.agentId !== undefined) {
                const known = state.agentEntries[entry.agentId] ?? [];

                return { ...next, agentEntries: { ...state.agentEntries, [entry.agentId]: append(known, { sequence: event.sequence, at: event.createdAt, entry }, batch) } };
            }

            if (entry.role !== 'assistant') {
                return { ...next, entries: appendEntry(state, entry, event, batch) };
            }

            // An entry with a block index closes only its own block; a later block of the message keeps streaming.
            const closes = (key: string): boolean => (entry.blockIndex === undefined ? key.startsWith(entry.messageId + ':') : key === `${entry.messageId}:${entry.blockIndex}`);
            const streamingBlocks = Object.fromEntries(Object.entries(state.streamingBlocks).filter(([key]) => !closes(key)));
            const key = blockKeyOf(entry);
            const replaced = key === null ? -1 : (blockPlaces(state.entries, batch).get(key) ?? -1);
            // A cut-off copy never replaces a finished entry of the same block.
            if (replaced !== -1 && entry.cutOff === true && (state.entries[replaced] as typeof entry).cutOff !== true) {
                return { ...next, streamingBlocks };
            }

            const entries = replaced === -1 ? appendEntry(state, entry, event, batch) : state.entries.map((known, index) => (index === replaced ? entry : known));

            return { ...next, entries, streamingBlocks };
        }
        case 'block.cut': {
            const { blockKey, cutReason } = event.data as ThreadEventEnvelope<'block.cut'>['data'];

            return { ...next, entries: state.entries.map((entry) => (entry.role === 'assistant' && blockKeyOf(entry) === blockKey ? { ...entry, cutOff: true, cutReason: cutReason ?? 'stopped' } : entry)) };
        }
        case 'stream.reset':
            return { ...next, streamingBlocks: {} };
        case 'turn': {
            const turn = event.data as ThreadEventEnvelope<'turn'>['data'];
            const isStart = turn.state === 'running' && (state.turn === null || state.turn.turnId !== turn.turnId || state.turn.state !== 'running');

            // A turn that stopped running streams nothing more; its unfinished text arrives as stored entries.
            const streamingBlocks = turn.state === 'running' ? state.streamingBlocks : {};

            // Settling notes at a turn's end is stored with the turn; a page that missed the live event still reads them again.
            const hasEnded = turn.state !== 'running' && turn.state !== 'pending' && turn.state !== 'waiting_for_account' && turn.state !== 'waiting_for_sandbox';

            return { ...next, turn, turnStartSequence: isStart ? event.sequence : state.turnStartSequence, streamingBlocks, notesVersion: hasEnded ? state.notesVersion + 1 : state.notesVersion };
        }
        case 'thread': {
            const data = event.data as ThreadEventEnvelope<'thread'>['data'];

            // Only the events a card change publishes carry the key; a turn's state event keeps the last one.
            return { ...next, thread: { ...data, showKey: data.showKey ?? next.thread?.showKey } };
        }
        case 'question':
            return { ...next, questionOpen: (event.data as ThreadEventEnvelope<'question'>['data']).open };
        case 'child': {
            const data = event.data as ThreadEventEnvelope<'child'>['data'];

            return { ...next, children: { ...state.children, [data.childThreadId]: { sequence: state.children[data.childThreadId]?.sequence ?? event.sequence, data } } };
        }
        case 'child.result': {
            const data = event.data as ThreadEventEnvelope<'child.result'>['data'];

            return state.childResults.some((result) => result.data.id === data.id) ? next : { ...next, childResults: [...state.childResults, { sequence: event.sequence, data: { ...data, at: event.createdAt } }] };
        }
        case 'stack.message': {
            const data = event.data as ThreadEventEnvelope<'stack.message'>['data'];

            return state.stackMessages.some((line) => line.sequence === event.sequence) ? next : { ...next, stackMessages: [...state.stackMessages, { sequence: event.sequence, data }] };
        }
        case 'repository': {
            const data = event.data as ThreadEventEnvelope<'repository'>['data'];

            return { ...next, repositories: { ...state.repositories, [data.repo]: { sequence: state.repositories[data.repo]?.sequence ?? event.sequence, data } } };
        }
        case 'api_requests.card': {
            const data = event.data as ThreadEventEnvelope<'api_requests.card'>['data'];

            const key = String(data.turnId);

            // A redraw only changes what the card says; it stays where the last send of its turn ended.
            const sequence = data.isRedraw === true ? (state.apiRequestCards[key]?.sequence ?? event.sequence) : event.sequence;

            return { ...next, apiRequestCards: { ...state.apiRequestCards, [key]: { sequence, data } } };
        }
        case 'agent.started':
        case 'agent.progress':
        case 'agent.finished': {
            const data = event.data as ThreadEventEnvelope<'agent.started'>['data'];

            return { ...next, agents: { ...state.agents, [data.id]: data } };
        }
        case 'notes.changed':
            return { ...next, notesVersion: state.notesVersion + 1 };
        case 'api_requests.changed':
            return { ...next, apiRequestsVersion: state.apiRequestsVersion + 1 };
        case 'diff.updated':
            return { ...next, diffVersion: state.diffVersion + 1 };
        case 'hold':
        case 'allowances.removed':
            return { ...next, holdVersion: state.holdVersion + 1 };
        case 'allowances.ended':
            return { ...next, holdVersion: state.holdVersion + 1, endedAllowances: [...state.endedAllowances, { sequence: event.sequence, at: event.createdAt, data: event.data as ThreadEventEnvelope<'allowances.ended'>['data'] }] };
        case 'auto_mode.off':
            return { ...next, autoModeOff: [...state.autoModeOff, { sequence: event.sequence, at: event.createdAt, data: event.data as ThreadEventEnvelope<'auto_mode.off'>['data'] }] };
        case 'claude.back':
            return { ...next, claudeBack: [...state.claudeBack, { sequence: event.sequence, at: event.createdAt, data: event.data as ThreadEventEnvelope<'claude.back'>['data'] }] };
        case 'action':
            return { ...next, actions: [...state.actions, { sequence: event.sequence, at: event.createdAt, data: event.data as ThreadEventEnvelope<'action'>['data'] }] };
        case 'comment': {
            const data = event.data as ThreadEventEnvelope<'comment'>['data'];
            const known = state.comments.some((comment) => comment.data.id === data.id);

            return { ...next, comments: known ? state.comments.map((comment) => (comment.data.id === data.id ? { ...comment, data } : comment)) : [...state.comments, { sequence: event.sequence, at: event.createdAt, data }] };
        }
        case 'decision': {
            const data = event.data as ThreadEventEnvelope<'decision'>['data'];
            const known = state.decisions.find((decision) => decision.data.id === data.id);
            const record = {
                sequence: known?.sequence ?? event.sequence,
                at: known?.at ?? event.createdAt,
                data,
                variantsSequence: known?.variantsSequence ?? (data.state === 'variants' ? event.sequence : null),
                pickSequence: known?.pickSequence ?? (data.pick !== null ? event.sequence : null),
            };

            return { ...next, decisions: known === undefined ? [...state.decisions, record] : state.decisions.map((decision) => (decision.data.id === data.id ? record : decision)) };
        }
        case 'armed_merge': {
            const data = event.data as ThreadEventEnvelope<'armed_merge'>['data'];
            const known = state.armedMerges.find((armed) => armed.data.id === data.id);

            return { ...next, armedMerges: known === undefined ? [...state.armedMerges, { sequence: event.sequence, at: event.createdAt, data }] : state.armedMerges.map((armed) => (armed.data.id === data.id ? { ...armed, data } : armed)) };
        }
        case 'public_limit': {
            const data = event.data as ThreadEventEnvelope<'public_limit'>['data'];

            return { ...next, limitCards: [...state.limitCards, { sequence: event.sequence, at: event.createdAt, data }] };
        }
        case 'separate_thread': {
            const data = event.data as ThreadEventEnvelope<'separate_thread'>['data'];
            const isKnown = state.separateThreads.some((card) => card.data.key === data.key);

            return { ...next, separateThreads: isKnown ? state.separateThreads.map((card) => (card.data.key === data.key ? { ...card, data } : card)) : [...state.separateThreads, { sequence: event.sequence, at: event.createdAt, data }] };
        }
        case 'setup': {
            const data = event.data as ThreadEventEnvelope<'setup'>['data'];

            return { ...next, setup: [...state.setup, { at: data.at ?? event.createdAt, data }] };
        }
        default:
            return next;
    }
}

/** `onAppend` hears of each event that added an entry to the transcript. */
export function reduceEvents(state: ThreadEventState, action: EventAction, onAppend?: (event: ThreadEventEnvelope) => void): ThreadEventState {
    switch (action.kind) {
        case 'events': {
            const batch: Batch = { lists: new Set(), blocks: null, onAppend };
            let next = state;

            for (const event of action.events) {
                if (event.sequence > next.lastSequence) {
                    next = applyEvent(event.sequence > next.lastSequence + 1 ? markBlocksUnseen(next) : next, event, batch);
                }
            }

            if (action.latestSequence !== undefined && action.latestSequence > next.lastSequence) {
                next = { ...markBlocksUnseen(next), lastSequence: action.latestSequence };
            }

            return next;
        }
        case 'connection':
            // Only the first catch-up is "catching-up". A later one refreshes a feed that already caught up, so the page
            // keeps what it shows; the same state when nothing changed, so a poll's status never re-renders the conversation.
            if (action.connection === 'catching-up' && state.connection !== 'connecting') {
                return state;
            }

            return state.connection === action.connection ? state : { ...state, connection: action.connection };
        case 'reset':
            return { ...initialEventState(), ...action.state };
    }
}
