import type { DraftComment, ReviewDraft } from '../types/review-page.ts';

/**
 * What a person did to their review that the server has not confirmed yet. The page shows these on top of the draft of the
 * server, and keeps them in the browser, so nothing gets lost without a connection.
 */
export type DraftChange =
    | { kind: 'save'; id: string; place: string; startLine: number | null; headSha: string | null; pageSha: string; body: string; quote: string | null; isKept: boolean; error?: string }
    | { kind: 'delete'; id: string; error?: string }
    | { kind: 'viewed'; paths: string[]; isViewed: boolean; error?: string };

/** A comment with a change that waits also says whether its line means nothing to GitHub. */
type ChangedComment = DraftComment & { isKept?: boolean };

/** `key` stays the same while the page shows the comment, also when it gets the id of GitHub: an open editor holds on to it. */
export type ShownComment = ChangedComment & { key: string };

/** Gives each comment the key it had. One that got another id is found by its place and its words. */
export function withKeys(before: ShownComment[], comments: ChangedComment[]): ShownComment[] {
    const gone = before.filter(({ id }) => !comments.some((comment) => comment.id === id));

    return comments.map((comment) => {
        const same = before.find(({ id }) => id === comment.id);

        if (same !== undefined) {
            return { ...comment, key: same.key };
        }

        const position = gone.findIndex(({ place, startLine, body }) => place === comment.place && startLine === comment.startLine && body === comment.body);

        return { ...comment, key: position === -1 ? comment.id : gone.splice(position, 1)[0].key };
    });
}

/** A new change replaces the earlier ones of the same comment, or of the same files. */
export function addChange(changes: DraftChange[], change: DraftChange): DraftChange[] {
    const earlier =
        change.kind === 'viewed'
            ? changes.flatMap((one): DraftChange[] => {
                  if (one.kind !== 'viewed') {
                      return [one];
                  }

                  const paths = one.paths.filter((path) => !change.paths.includes(path));

                  return paths.length === 0 ? [] : [paths.length === one.paths.length ? one : { ...one, paths }];
              })
            : changes.filter((one) => one.kind === 'viewed' || one.id !== change.id);

    return [...earlier, change];
}

function withComment(comments: DraftComment[], change: Extract<DraftChange, { kind: 'save' }>): DraftComment[] {
    const next: ChangedComment = { id: change.id, place: change.place, startLine: change.startLine, headSha: change.headSha, isKept: change.isKept, body: change.body, quote: change.quote, state: change.error === undefined ? 'saving' : 'failed', error: change.error ?? null };

    return comments.some(({ id }) => id === change.id) ? comments.map((comment) => (comment.id === change.id ? next : comment)) : [...comments, next];
}

/** The draft as the person left it. */
export function applyChanges(draft: ReviewDraft, changes: DraftChange[]): ReviewDraft {
    return changes.reduce<ReviewDraft>((current, change) => {
        if (change.kind === 'save') {
            return { ...current, comments: withComment(current.comments, change) };
        }

        if (change.kind === 'delete') {
            const comments = change.error === undefined ? current.comments.filter(({ id }) => id !== change.id) : current.comments.map((comment) => (comment.id === change.id ? { ...comment, state: 'delete_failed' as const, error: change.error ?? null } : comment));

            return { ...current, comments };
        }

        const viewed = { ...current.viewed };
        change.paths.forEach((path) => {
            if (change.isViewed) {
                viewed[path] = 'viewed';
            } else {
                delete viewed[path];
            }
        });

        return { ...current, viewed, viewedError: change.error ?? current.viewedError };
    }, draft);
}

/** The change to send now. One that the server refused waits for the person. */
export const nextChange = (changes: DraftChange[]): DraftChange | null => changes.find(({ error }) => error === undefined) ?? null;
