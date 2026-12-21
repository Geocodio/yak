import { router, usePage } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { reviewItems, reviewLoop } from '@/routes/threads';
import type { ReviewTabItem } from '@/types/reviews';
import type { SharedProps } from '@/types/shared';
import { failureOptions } from './ReviewParts';
import type { ReviewPullRequestRef } from './reviewFocus';
import { pressed, type ItemAction, type LoopAction } from './reviewTab';

type Visit = { url: string; data: Record<string, string | number | null> };

/** Sends one press beside whatever else the page loads; a refusal comes back as its reason, null means it was taken. */
export function sendPress({ url, data }: Visit): Promise<string | null> {
    return new Promise((resolve) => {
        let reason: string | null = null;
        router.post(url, data, {
            async: true,
            showProgress: false,
            preserveScroll: true,
            preserveState: true,
            // A refusal of the thread's own rules comes back with the page, as its error message.
            onSuccess: (page) => { reason = (page.props as Partial<SharedProps>).flash?.error ?? null; },
            ...failureOptions((failure) => { reason = failure.text; }),
            onFinish: () => resolve(reason),
        });
    });
}

/**
 * The presses on review items. An item shows what was pressed at once, over the server's data, until the server has
 * answered; a refusal takes it back and leaves its reason. Presses go out one after another, so Undo never overtakes Fix it.
 */
export function useItemActions(threadId: string) {
    const person = usePage<SharedProps>().props.auth.user;
    const [shown, setShown] = useState<Record<string, Pick<ReviewTabItem, 'state' | 'request'>>>({});
    const [refusals, setRefusals] = useState<Record<string, string>>({});
    const queue = useRef<Promise<unknown>>(Promise.resolve());
    const latest = useRef<Record<string, number>>({});
    const refused = useRef(new Set<string>());

    const press = (pullRequest: ReviewPullRequestRef, item: ReviewTabItem, action: ItemAction, option: string | null = null): void => {
        const turn = (latest.current[item.key] ?? 0) + 1;
        latest.current[item.key] = turn;
        setShown((all) => ({ ...all, [item.key]: pressed(item, action, option, person?.name ?? '') }));
        setRefusals(({ [item.key]: _, ...rest }) => rest);

        queue.current = queue.current.then(async () => {
            // There is nothing to undo when the press before it was refused.
            const reason = action === 'undo' && refused.current.has(item.key) ? null : await sendPress({ url: reviewItems.url(threadId), data: { ...pullRequest, key: item.key, action, ...(option === null ? {} : { option }) } });

            if (reason === null) {
                refused.current.delete(item.key);
            } else {
                refused.current.add(item.key);
            }
            if (latest.current[item.key] !== turn) {
                return;
            }
            setShown(({ [item.key]: _, ...rest }) => rest);
            if (reason !== null) {
                setRefusals((all) => ({ ...all, [item.key]: reason }));
            }
        });
    };

    return { press, refusals, withPresses: (items: ReviewTabItem[]): ReviewTabItem[] => items.map((item) => (shown[item.key] === undefined ? item : { ...item, ...shown[item.key] })) };
}

/** The presses on the whole review of one pull request: Fix all, Continue, Retry and Review now. Gives the reason of a refusal. */
export function useLoopAction(threadId: string) {
    const [isPending, setIsPending] = useState(false);
    const start = async (pullRequest: ReviewPullRequestRef, action: LoopAction): Promise<string | null> => {
        setIsPending(true);
        const refusal = await sendPress({ url: reviewLoop.url(threadId), data: { ...pullRequest, action } });
        setIsPending(false);

        return refusal;
    };

    return { start, isPending };
}
