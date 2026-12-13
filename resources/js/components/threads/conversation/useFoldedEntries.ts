import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { decodeFragment, openingFragment } from '@/lib/initialFragment';
import { agentCardId, isRunning, type AgentRowData } from '@/threads/panels/agents/agentsState';
import type { ThreadRunSummary } from '@/types/threads';
import { foldConversation, keyOfFragment, newestReplies, nextWatched, type WatchedRange } from './foldConversation';
import type { ConversationEntry } from './mergeConversation';

type Visit = {
    threadId: string;
    lastReadSequence: number | null;
    watched: WatchedRange[];
    leftAt: number | null;
    replies: ReturnType<typeof newestReplies> | null;
    openKeys: ReadonlySet<string>;
    /** Helpers that ran in this visit; their cards stay, so a card never goes away under its reader. */
    helperKeys: ReadonlySet<string>;
};

/**
 * The conversation as this visit folds it. The read position, the newest reply and what the person opened are kept for
 * the visit, so nothing folds or opens by itself while somebody reads. `isSettled` is true once the stored events are
 * loaded; `leftAt` is where the person was when they left the tab, when the page marks what came since.
 */
export function useFoldedEntries({ threadId, entries, runs, isWorking, lastReadSequence, leftAt, isSettled, helpers }: { threadId: string; entries: ConversationEntry[]; runs: ThreadRunSummary[]; isWorking: boolean; lastReadSequence: number | null; leftAt: number | null; isSettled: boolean; helpers: ReadonlyArray<AgentRowData> }): { entries: ConversationEntry[]; toggle: (key: string) => void } {
    const visit = useRef<Visit | null>(null);
    const [, rerender] = useState(0);

    if (visit.current === null || visit.current.threadId !== threadId) {
        visit.current = { threadId, lastReadSequence, watched: [], leftAt, replies: null, openKeys: new Set(), helperKeys: new Set() };
    }

    const current = visit.current;
    const lastEndedSequence = runs.reduce((last, run) => (run.isActive ? last : Math.max(last, run.afterSequence)), 0);
    current.watched = nextWatched(current.watched, { isWorking, lastEndedSequence, leftAt: leftAt === current.leftAt ? null : leftAt });
    current.leftAt = leftAt;

    if (isSettled && current.replies === null && entries.length > 0) {
        current.replies = newestReplies(entries, runs);
    }

    const rows = new Map(helpers.map((helper) => [helper.toolUseId, helper]));
    const started = entries.flatMap((entry) => {
        const item = entry.type === 'event' && entry.item.kind === 'agent' ? entry.item : null;
        const row = item === null ? undefined : rows.get(item.toolUseId ?? null);

        return item !== null && !current.helperKeys.has(item.key) && (row === undefined ? isWorking : isRunning(row)) ? [item.key] : [];
    });

    if (started.length > 0) {
        current.helperKeys = new Set([...current.helperKeys, ...started]);
    }

    const open = useCallback((change: (keys: Set<string>) => void) => {
        if (visit.current !== null) {
            const keys = new Set(visit.current.openKeys);
            change(keys);
            visit.current.openKeys = keys;
            rerender((count) => count + 1);
        }
    }, []);

    // A link to a folded message opens what holds it; `useFragmentScroll` then finds it on the page.
    const helpersRef = useRef(helpers);
    helpersRef.current = helpers;
    useEffect(() => {
        const follow = (fragment: string) => {
            const key = keyOfFragment(decodeFragment(fragment), helpersRef.current.map((helper) => ({ cardId: agentCardId(helper.id), toolUseId: helper.toolUseId })));

            if (key !== null) {
                open((keys) => keys.add(key));
            }
        };
        const onHashChange = () => follow(window.location.hash.slice(1));

        follow(window.location.hash.slice(1) || openingFragment(threadId));
        window.addEventListener('hashchange', onHashChange);

        return () => window.removeEventListener('hashchange', onHashChange);
    }, [threadId, helpers.length, open]);

    const { watched, openKeys, replies, helperKeys } = current;
    const folded = useMemo(
        () => foldConversation(entries, { lastReadSequence: current.lastReadSequence, openKeys, ...(replies ?? newestReplies(entries, runs)), runs, watched, isWorking, keepShown: helperKeys }),
        [entries, current, openKeys, replies, runs, watched, isWorking, helperKeys],
    );
    const foldedRef = useRef(folded);
    foldedRef.current = folded;

    const toggle = useCallback(
        (key: string) => {
            const item = foldedRef.current.flatMap((entry) => (entry.type === 'event' && entry.item.key === key ? [entry.item] : []))[0];

            open((keys) => {
                if (item?.isOpen === true) {
                    [key, ...(item.members ?? []).map((member) => member.key)].forEach((each) => keys.delete(each));
                } else {
                    keys.add(key);
                }
            });
        },
        [open],
    );

    return { entries: folded, toggle };
}
