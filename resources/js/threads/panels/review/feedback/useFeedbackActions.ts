import { useRef, useState } from 'react';
import { reviewItems } from '@/routes/threads';
import { askAgain, choose, reply, sync } from '@/routes/threads/feedback';
import type { FeedbackItem, FeedbackStateKey } from '@/types/feedback';
import type { ReviewPullRequestRef } from '../reviewFocus';
import { sendPress } from '../useReviewActions';

type ItemPress = 'fix' | 'dismiss' | 'undo' | 'revert' | 'option';

/** What a comment looks like the moment a person pressed, before the server answers. */
const SHOWN_AS: Record<ItemPress, FeedbackStateKey> = { fix: 'next', revert: 'next', option: 'next', dismiss: 'left', undo: 'reading' };

/**
 * The presses on what people said. A comment shows what was pressed at once; a refusal takes it back and leaves its
 * reason. One press at a time goes out for each comment.
 */
export function useFeedbackActions(threadId: string, pullRequest: ReviewPullRequestRef | null) {
    const [shown, setShown] = useState<Record<string, FeedbackStateKey>>({});
    const [refusals, setRefusals] = useState<Record<string, string>>({});
    const underWay = useRef(new Set<string>());

    const send = async (key: string, url: string, data: Record<string, string | number | null>, as: FeedbackStateKey | null): Promise<boolean> => {
        if (pullRequest === null || underWay.current.has(key)) {
            return false;
        }
        underWay.current.add(key);
        setRefusals(({ [key]: _, ...rest }) => rest);
        if (as !== null) {
            setShown((all) => ({ ...all, [key]: as }));
        }
        const refusal = await sendPress({ url, data: { ...pullRequest, ...data } });
        underWay.current.delete(key);
        setShown(({ [key]: _, ...rest }) => rest);
        if (refusal !== null) {
            setRefusals((all) => ({ ...all, [key]: refusal }));
        }

        return refusal === null;
    };

    return {
        refusals,
        withPresses: (items: FeedbackItem[]): FeedbackItem[] => items.map((item) => (shown[item.key] === undefined ? item : { ...item, state: shown[item.key], canUndo: false })),
        press: (item: FeedbackItem, action: ItemPress, option: string | null = null) => send(item.key, reviewItems.url(threadId), { key: item.key, action, hash: item.textHash, ...(option === null ? {} : { option }) }, SHOWN_AS[action]),
        reply: (item: FeedbackItem, body: string) => send(item.key, reply.url(threadId), { key: item.key, body }, 'posting'),
        choose: (item: FeedbackItem, login: string | null, reason: string) => send(item.key, choose.url(threadId), { clash: item.clash, login, reason }, null),
        askAgain: (login: string) => send(`ask:${login}`, askAgain.url(threadId), { login }, null),
        sync: () => send('sync', sync.url(threadId), {}, null),
    };
}

export type FeedbackActions = ReturnType<typeof useFeedbackActions>;
