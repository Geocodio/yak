import type { ThreadEventState } from '../../types/thread-events';
import { type EventAction, initialEventState, reduceEvents } from './reducer.ts';

export type ThreadEventFeed = { state: ThreadEventState; entrySequences: number[]; entryTimes: string[] };

export function initialFeed(): ThreadEventFeed {
    return { state: initialEventState(), entrySequences: [], entryTimes: [] };
}

/**
 * Runs `reduceEvents` unchanged and records the envelope sequence of every entry it appended.
 * `entrySequences[i]` is the sequence of `state.entries[i]` and `entryTimes[i]` its time; an entry the reducer dropped records nothing.
 */
export function reduceFeed(feed: ThreadEventFeed, action: EventAction): ThreadEventFeed {
    if (action.kind !== 'events') {
        const state = reduceEvents(feed.state, action);

        if (state === feed.state && action.kind !== 'reset') {
            return feed;
        }

        return action.kind === 'reset' ? { state, entrySequences: [], entryTimes: [] } : { state, entrySequences: feed.entrySequences, entryTimes: feed.entryTimes };
    }

    let { state, entrySequences, entryTimes } = feed;

    for (const event of action.events) {
        const before = state.entries.length;
        state = reduceEvents(state, { kind: 'events', events: [event] });

        if (state.entries.length > before) {
            entrySequences = [...entrySequences, event.sequence];
            entryTimes = [...entryTimes, event.createdAt];
        }
    }

    if (action.latestSequence !== undefined) {
        state = reduceEvents(state, { kind: 'events', events: [], latestSequence: action.latestSequence });
    }

    // A poll that brought nothing new keeps the same feed, so the conversation does not re-render.
    return state === feed.state ? feed : { state, entrySequences, entryTimes };
}

export type HeldFeed = { threadId: string; feed: ThreadEventFeed };
export type HeldAction = { threadId: string; action: EventAction } | { threadId: string; start: ThreadEventFeed };

/** A feed belongs to one thread: an action for another thread (a late answer after a move) changes nothing. */
export function reduceHeldFeed(held: HeldFeed, action: HeldAction): HeldFeed {
    if ('start' in action) {
        return { threadId: action.threadId, feed: action.start };
    }

    if (action.threadId !== held.threadId) {
        return held;
    }

    const feed = reduceFeed(held.feed, action.action);

    return feed === held.feed ? held : { threadId: held.threadId, feed };
}
