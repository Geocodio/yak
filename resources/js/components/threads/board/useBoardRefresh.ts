import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ThreadBoard } from '@/types/redesign';
import type { ThreadEventState } from '@/types/thread-events';

/** What the main page shows of its sub-threads, read together so no part of the page is older than another. */
export const BOARD_PROPS = ['board', 'familyPullRequests', 'reviewPages', 'familyLinearIssues', 'openQuestions', 'checklist'];

/**
 * Reads the board again at once when a sub-thread starts or reports another state, so a row does not wait for the next
 * poll. What the event feed replays on opening the page is already in the board.
 */
export function useBoardRefresh(threadId: string, board: ThreadBoard | null, children: ThreadEventState['children']): void {
    const signature = Object.entries(children)
        .map(([id, { data }]) => `${id}:${data.state}`)
        .join(',');
    const last = useRef({ threadId, signature: '' });

    useEffect(() => {
        const before = last.current;
        last.current = { threadId, signature };

        if (signature === '' || signature === before.signature) {
            return;
        }

        const isReplay = before.threadId !== threadId || before.signature === '';
        const isUnknown = Object.keys(children).some((id) => !board?.rows.some((row) => row.threadId === id));

        if (!isReplay || isUnknown) {
            router.reload({ only: BOARD_PROPS });
        }
        // The board itself is not a reason to read the board again.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [threadId, signature]);
}
