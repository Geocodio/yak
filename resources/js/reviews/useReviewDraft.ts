import { useEffect, useMemo, useRef, useState } from 'react';
import { viewed as viewedRoute } from '@/routes/reviews';
import { deleteMethod as deleteComment, save as saveComment } from '@/routes/reviews/comments';
import type { DraftComment, ReviewDraft } from '@/types/review-page';
import { addChange, applyChanges, nextChange, withKeys, type DraftChange, type ShownComment } from './draftChanges';
import { ReviewRequestFailed, sendReviewRequest } from './reviewRequest';

export type PullAddress = { repoSlug: string; number: number };

/** `headSha` is the commit of the diff with the line, and `pageSha` the newest commit on screen: the review is about that one. */
export type NewComment = { place: string; startLine: number | null; headSha: string; pageSha: string; body: string; quote: string | null; isKept?: boolean };

/** The review of the person as they left it, and the only way to change it. */
export type ReviewDraftHandle = Omit<ReviewDraft, 'comments'> & {
    comments: ShownComment[];
    /** Adds a comment to the pending review of the person. */
    addComment: (comment: NewComment) => void;
    /** Other words for the same lines: the comment keeps the commit it was written on. */
    changeComment: (comment: ShownComment, body: string, pageSha: string) => void;
    removeComment: (comment: DraftComment) => void;
    setViewed: (paths: string[], isViewed: boolean) => void;
    /** Sends the changes that the server refused once more. */
    retry: () => void;
    /** Changes that Yak does not have yet. */
    waiting: number;
    /** Changes that Yak or GitHub did not take. */
    refused: number;
};

const RETRY_MS = 5000;
/** The server takes no longer quote. */
const QUOTE_LENGTH = 5000;

function parse(value: string | null): DraftChange[] {
    try {
        const stored: unknown = JSON.parse(value ?? '[]');

        return Array.isArray(stored) ? (stored as DraftChange[]) : [];
    } catch {
        return [];
    }
}

function readChanges(key: string): DraftChange[] {
    try {
        return parse(localStorage.getItem(key));
    } catch {
        return [];
    }
}

/** Keeps a value in the browser; null takes it out. */
export function keep(key: string, value: string | null): void {
    try {
        if (value === null) {
            localStorage.removeItem(key);
        } else {
            localStorage.setItem(key, value);
        }
    } catch {
        // A browser without room for it still has the value in memory.
    }
}

export const reviewKey = (userId: number, { repoSlug, number }: PullAddress): string => `yak:review:${userId}:${repoSlug}:${number}`;

/**
 * Every change shows at once and waits in the browser until the server has it, so a lost connection or a reload loses
 * nothing. The changes go one after the other, because GitHub allows one pending review for each person.
 */
export function useReviewDraft({ address, userId, server, isOnline }: { address: PullAddress; userId: number; server: ReviewDraft; isOnline: boolean }): ReviewDraftHandle {
    const { repoSlug, number } = address;
    const storageKey = reviewKey(userId, address);
    const [known, setKnown] = useState(server);
    const [changes, setChanges] = useState<DraftChange[]>(() => readChanges(storageKey));
    const [attempt, setAttempt] = useState(0);
    const isSending = useRef(false);
    const shownBefore = useRef<ShownComment[]>([]);

    useEffect(() => setKnown(server), [server]);
    useEffect(() => keep(storageKey, changes.length === 0 ? null : JSON.stringify(changes)), [storageKey, changes]);

    // Every tab of this review shares the changes that wait. Each tab sends them, which is safe: a comment keeps its id.
    useEffect(() => {
        const follow = (event: StorageEvent) => {
            if (event.key === storageKey) {
                // A change that is on its way stays the same object, so its answer still takes it away.
                setChanges((current) => parse(event.newValue).map((one) => current.find((known) => JSON.stringify(known) === JSON.stringify(one)) ?? one));
            }
        };
        window.addEventListener('storage', follow);

        return () => window.removeEventListener('storage', follow);
    }, [storageKey]);

    const change = nextChange(changes);

    useEffect(() => {
        if (change === null || !isOnline || isSending.current) {
            return;
        }

        isSending.current = true;
        const request =
            change.kind === 'viewed'
                ? sendReviewRequest<ReviewDraft>(viewedRoute({ repoSlug, number }), userId, { paths: change.paths, is_viewed: change.isViewed })
                : change.kind === 'delete'
                  ? sendReviewRequest<ReviewDraft>(deleteComment({ repoSlug, number, comment: change.id }), userId)
                  : sendReviewRequest<ReviewDraft>(saveComment({ repoSlug, number, comment: change.id }), userId, { place: change.place, start_line: change.startLine, head_sha: change.headSha, page_sha: change.pageSha, body: change.body, quote: change.quote, is_kept: change.isKept });

        request
            .then((answer) => {
                isSending.current = false;
                setKnown(answer);
                setChanges((current) => current.filter((one) => one !== change));
                // A change that came in meanwhile waited for this answer.
                setAttempt((value) => value + 1);
            })
            .catch((failure: unknown) => {
                isSending.current = false;

                if (failure instanceof ReviewRequestFailed && !failure.isTemporary) {
                    setChanges((current) => current.map((one) => (one === change ? { ...one, error: failure.message } : one)));
                    setAttempt((value) => value + 1);
                } else {
                    setTimeout(() => setAttempt((value) => value + 1), RETRY_MS);
                }
            });
    }, [change, isOnline, attempt, repoSlug, number, userId]);

    return useMemo((): ReviewDraftHandle => {
        const put = (next: DraftChange) => setChanges((current) => addChange(current, next));
        const shown = applyChanges(known, changes);
        shownBefore.current = withKeys(shownBefore.current, shown.comments);

        return {
            ...shown,
            comments: shownBefore.current,
            addComment: (comment) => put({ kind: 'save', id: crypto.randomUUID(), ...comment, quote: comment.quote === null ? null : [...comment.quote].slice(0, QUOTE_LENGTH).join(''), isKept: comment.isKept ?? false }),
            changeComment: (comment, body, pageSha) => put({ kind: 'save', id: comment.id, place: comment.place, startLine: comment.startLine, headSha: comment.headSha, pageSha, body, quote: comment.quote, isKept: comment.isKept ?? comment.state === 'kept' }),
            removeComment: (comment) => put({ kind: 'delete', id: comment.id }),
            setViewed: (paths, isViewed) => paths.length > 0 && put({ kind: 'viewed', paths, isViewed }),
            retry: () => setChanges((current) => current.map(({ error: _error, ...one }) => one as DraftChange)),
            waiting: changes.filter(({ error }) => error === undefined).length,
            refused: changes.filter(({ error }) => error !== undefined).length,
        };
    }, [known, changes]);
}
