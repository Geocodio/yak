import { content as contentRoute, files as filesRoute } from '@/routes/reviews';
import type { Fetched } from '@/types/async';
import type { ReviewFile, ReviewFiles } from '@/types/review-page';
import type { ThreadDiffFile } from '@/types/thread-changes';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { commitsOf, type Range } from './ranges';
import type { PullAddress } from './useReviewDraft';

/** A large pull request takes many pages of GitHub, and the job that reads them may run for a minute. */
const PATIENT = { maxTries: 60 };

export type ShownFiles = {
    /** Null while GitHub has not answered. */
    files: ReviewFile[] | null;
    /** The files of the whole pull request, whatever range shows. Null while GitHub has not answered. */
    all: ReviewFile[] | null;
    isFailed: boolean;
    /** The commits to compare are gone after a force push, so every change shows. */
    isRewritten: boolean;
    /** GitHub gives a part of a large comparison only. */
    isTruncated: boolean;
    retry: () => void;
};

/** The files of the range on screen, at the commit on screen. */
export function useReviewFiles(address: PullAddress, { headSha, baseBranch }: { headSha: string; baseBranch: string }, range: Range): ShownFiles {
    const commits = commitsOf(range, headSha);
    const isGone = range.kind === 'since' && range.commits === null;
    const whole = useLinearAnswer<ReviewFiles>(filesRoute.url(address, { query: { head: headSha, base: baseBranch } }), PATIENT);
    const part = useLinearAnswer<ReviewFiles>(commits === null || isGone ? null : filesRoute.url(address, { query: { head: commits.head, base: baseBranch, from: commits.from } }), PATIENT);
    const isRewritten = isGone || part.answer?.data?.isRewritten === true;
    const all = whole.answer?.data?.files ?? null;

    if (commits === null || isRewritten) {
        return { files: all, all, isFailed: all === null && whole.answer?.state === 'unreachable', isRewritten, isTruncated: whole.answer?.data?.isTruncated === true, retry: whole.retry };
    }

    const changed = part.answer?.data?.files ?? null;
    // Commits that came in from the base branch bring files that are no part of the pull request.
    const paths = range.kind === 'since' && all !== null ? new Set(all.map(({ path }) => path)) : null;
    const isPartFailed = part.answer?.state === 'unreachable' && changed === null;
    const isWholeFailed = range.kind === 'since' && whole.answer?.state === 'unreachable' && all === null;

    return {
        all,
        files: changed === null || (range.kind === 'since' && all === null) ? null : changed.filter(({ path }) => paths === null || paths.has(path)),
        isFailed: isPartFailed || isWholeFailed,
        isRewritten,
        // A cut list of all files also hides the files of the range that it does not name.
        isTruncated: part.answer?.data?.isTruncated === true || (paths !== null && whole.answer?.data?.isTruncated === true),
        retry: () => {
            if (isPartFailed) {
                part.retry();
            }
            if (isWholeFailed) {
                whole.retry();
            }
        },
    };
}

const STATUS: Record<string, ThreadDiffFile['status']> = { added: 'added', removed: 'deleted', renamed: 'renamed' };

/** A file of GitHub as the diff viewer of a thread takes it. */
export function asDiffFile(file: ReviewFile): ThreadDiffFile {
    const hasLines = file.additions + file.deletions > 0;

    return { id: 0, repo: '', path: file.path, oldPath: file.oldPath, status: STATUS[file.status] ?? 'modified', additions: file.additions, deletions: file.deletions, isBinary: file.patch === null && !hasLines && file.status !== 'renamed', sizeBytes: null, isTooLarge: file.patch === null && hasLines };
}

const WAIT_MS = 1000;
const MAX_TRIES = 15;

/** One whole file at a commit. GitHub answers a job, so it can take some questions. */
export async function loadFile(address: PullAddress, headSha: string, path: string): Promise<string> {
    for (let tries = 0; tries < MAX_TRIES; tries++) {
        const response = await fetch(contentRoute.url(address, { query: { head: headSha, path, ...(tries === 0 ? {} : { retry: 1 }) } }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            break;
        }

        const answer = (await response.json()) as Fetched<{ content: string | null }>;

        if (answer.data !== null) {
            if (answer.data.content === null) {
                throw new Error('This file cannot be shown here. It is gone, too large or not text.');
            }

            return answer.data.content;
        }

        if (answer.state === 'unreachable' && tries > 1) {
            break;
        }

        await new Promise((resolve) => setTimeout(resolve, WAIT_MS));
    }

    throw new Error('GitHub did not give the file. Click to try again.');
}

/** A file without changes, in the form of a diff with context lines only. */
export function wholeFilePatch(content: string): string {
    const lines = (content.endsWith('\n') ? content.slice(0, -1) : content).split('\n');

    return `@@ -1,${lines.length} +1,${lines.length} @@\n${lines.map((line) => ` ${line}`).join('\n')}\n`;
}
