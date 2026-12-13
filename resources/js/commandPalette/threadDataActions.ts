import { isPullRequestLive, openPullRequests } from '../lib/pullRequests.ts';
import type { PaletteAction } from './types.ts';

/** The window event the plan board listens for; `command` says what the key asked of it. */
export const BOARD_COMMAND_EVENT = 'yak:board-command';
export type BoardCommand = 'start' | 'show' | 'next' | 'previous' | 'timeline';

export function sendBoardCommand(command: BoardCommand): void {
    window.dispatchEvent(new CustomEvent(BOARD_COMMAND_EVENT, { detail: { command } }));
}

export type ThreadActionData = {
    id: string;
    branch: string | null;
    previewUrl: string | null;
    previewTargets?: { title: string; url: string | null }[];
    pullRequestUrl: string | null;
    /** The pull requests of the main thread and its sub-threads, in merge order. */
    familyPullRequests?: { url: string; state: 'open' | 'draft' | 'merged' | 'closed' }[];
    /** What the plan board offers; null while the thread has no board. Left out for a search result, which has neither. */
    board?: { canStart: boolean } | null;
};

const openInNewWindow = (url: string): void => {
    window.open(url, '_blank', 'noopener');
};

/** The toast helper loads on use, so this module stays importable without the UI package. */
function notify(message: string, kind: 'success' | 'error'): void {
    import('@geocodio/console-ui').then(({ toast }) => toast[kind](message));
}

function copy(text: string, success: string, failure: string): void {
    navigator.clipboard.writeText(text).then(
        () => notify(success, 'success'),
        () => notify(failure, 'error'),
    );
}

function openPreviewAction(thread: ThreadActionData): PaletteAction {
    const base: PaletteAction = { id: 'thread-open-preview', label: 'Open preview in a new window', keywords: ['preview', 'site', 'app', 'browser', 'url', 'website'], hint: 'new window', shortcut: 'openPreview' };
    if (thread.previewUrl === null) {
        return { ...base, unavailable: 'This thread has no preview yet' };
    }

    const targets = (thread.previewTargets ?? []).filter((target): target is { title: string; url: string } => target.url !== null);
    if (targets.length >= 2) {
        return {
            ...base,
            steps: {
                title: 'Open preview',
                placeholder: 'Pick a preview…',
                items: (query) =>
                    targets
                        .filter((target) => target.title.toLowerCase().includes(query.trim().toLowerCase()))
                        .map((target, index) => ({ id: `thread-open-preview-${index}`, label: target.title, keywords: [], hint: 'new window', run: () => openInNewWindow(target.url) })),
            },
        };
    }

    return { ...base, run: () => openInNewWindow(thread.previewUrl as string) };
}

function openAllPullRequestsAction(pullRequests: NonNullable<ThreadActionData['familyPullRequests']>): PaletteAction {
    const liveCount = pullRequests.filter(isPullRequestLive).length;
    const base: PaletteAction = { id: 'thread-open-all-pull-requests', label: 'Open all pull requests in merge order', keywords: ['pr', 'pull', 'requests', 'github', 'review', 'all'], hint: 'new windows', shortcut: 'openAllPullRequests' };
    if (liveCount === 0) {
        return { ...base, unavailable: 'This thread has no open pull requests' };
    }

    return {
        ...base,
        run: () => {
            const { blocked } = openPullRequests(pullRequests);
            if (blocked > 0) {
                notify('Your browser blocked some tabs. Allow pop-ups for Yak and try again.', 'error');
            }
        },
    };
}

function boardActions(board: ThreadActionData['board']): PaletteAction[] {
    const send = (command: BoardCommand) => () => sendBoardCommand(command);
    const noBoard = board === null || board === undefined ? 'This thread has no board' : undefined;

    return [
        { id: 'thread-start-plan', label: 'Start the plan', keywords: ['board', 'plan', 'run', 'begin'], shortcut: 'startPlan', unavailable: noBoard ?? (board?.canStart ? undefined : 'The plan has nothing to start'), run: send('start') },
        { id: 'thread-show-board', label: 'Show the board', keywords: ['plan', 'rows', 'agents', 'sub-threads'], shortcut: 'showBoard', unavailable: noBoard, run: send('show') },
        { id: 'thread-next-board-row', label: 'Next row on the board', keywords: ['down'], shortcut: 'nextBoardRow', unavailable: noBoard, run: send('next') },
        { id: 'thread-previous-board-row', label: 'Previous row on the board', keywords: ['up'], shortcut: 'previousBoardRow', unavailable: noBoard, run: send('previous') },
    ];
}

/** The thread actions that need only the thread's own data. The thread page and the search results both use them. */
export function threadDataActions(thread: ThreadActionData): PaletteAction[] {
    const pullRequestUrl = thread.pullRequestUrl;
    const branch = thread.branch;

    return [
        openPreviewAction(thread),
        {
            id: 'thread-open-pull-request',
            label: 'Open pull request on GitHub',
            keywords: ['pr', 'pull', 'request', 'github', 'review'],
            hint: 'new window',
            shortcut: 'openPullRequest',
            ...(pullRequestUrl === null ? { unavailable: 'This thread has no pull request yet' } : { run: () => openInNewWindow(pullRequestUrl) }),
        },
        ...(thread.familyPullRequests === undefined ? [] : [openAllPullRequestsAction(thread.familyPullRequests)]),
        ...(thread.board === undefined ? [] : boardActions(thread.board)),
        ...(branch === null ? [] : [{ id: 'thread-copy-branch', label: 'Copy branch name', keywords: ['git', 'clipboard'], run: () => copy(branch, 'Copied the branch name', 'Could not copy the branch name.') }]),
        {
            id: 'thread-copy-link',
            label: 'Copy thread link',
            keywords: ['url', 'clipboard'],
            run: () => copy(`${window.location.origin}/threads/${thread.id}`, 'Link copied', 'Could not copy the link'),
        },
    ];
}
