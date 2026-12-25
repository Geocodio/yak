import type { ActionRun } from '@/types/async';
import type { RepositoryAccess } from '@/types/repositories';

/** The run kinds behind the card: linking the GitHub account, and asking GitHub again who may open what. */
export const CONNECT_RUN = 'github.connect';
export const CHECK_RUN = 'repository-access.check';

/** What keeps a person from working in a repository, and so what the card shows. */
export type AccessView =
    | { kind: 'connect' }
    /** Connected before, but Yak can no longer ask GitHub in this person's name. */
    | { kind: 'reconnect' }
    | { kind: 'connecting'; step: string | null }
    | { kind: 'cancelled' }
    | { kind: 'failed'; message: string }
    | { kind: 'taken'; login: string; name: string }
    | { kind: 'sign_in_missing' }
    | { kind: 'use_browser' }
    | { kind: 'reading' }
    | { kind: 'unreachable' }
    | { kind: 'empty'; login: string };

type Input = {
    /** Null while nobody is signed in and inside the phone's web view: there is nothing to show. */
    access: RepositoryAccess | null;
    hasRepositories: boolean;
    connectRun?: ActionRun | null;
    /** The `github` error of the page the person came back to, when they did not finish on GitHub. */
    connectError?: string;
};

/** Null when nothing is in the way. The first thing in the way wins: without a GitHub account no other reason matters. */
export function accessView({ access, hasRepositories, connectRun = null, connectError }: Input): AccessView | null {
    if (access === null) {
        return null;
    }

    if (access.state === 'not_connected') {
        return connectView(access, connectRun, connectError);
    }

    if (hasRepositories) {
        return null;
    }

    if (access.state === 'reading' || access.state === 'unreachable') {
        return { kind: access.state };
    }

    return { kind: 'empty', login: access.login ?? '' };
}

function connectView(access: RepositoryAccess, run: ActionRun | null, error: string | undefined): AccessView {
    // The account is saved a moment before the page hears of it, so a finished run still counts as connecting.
    if (run?.status === 'pending' || run?.status === 'done') {
        return run.status === 'done' && !isFresh(run) ? connectStart(access) : { kind: 'connecting', step: run.status === 'done' ? null : run.message };
    }

    if (error !== undefined) {
        return error.includes('access_denied') ? { kind: 'cancelled' } : { kind: 'failed', message: 'GitHub sent you back before the sign-in was finished.' };
    }

    if (run?.status === 'failed') {
        const taken = run.result?.taken as { name: string; login: string } | undefined;

        return taken === undefined ? { kind: 'failed', message: run.message ?? 'GitHub did not accept the sign-in.' } : { kind: 'taken', ...taken };
    }

    return connectStart(access);
}

function connectStart(access: RepositoryAccess): AccessView {
    return { kind: access.canConnect ? 'connect' : 'sign_in_missing' };
}

/** The Mac and iPhone apps cannot connect an account, so each view with a button for it sends the person to the browser there. */
export function viewInApp(view: AccessView): AccessView {
    return ['connect', 'reconnect', 'cancelled', 'failed', 'taken'].includes(view.kind) ? { kind: 'use_browser' } : view;
}

/** A person who disconnected after a connect of this visit sees the start again, not a spinner. */
function isFresh(run: ActionRun): boolean {
    return run.finishedAt !== null && Date.now() - new Date(run.finishedAt).getTime() < 15_000;
}
