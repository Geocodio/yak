import type { SharedFile, ThreadPreviewTarget } from '../../types/threads.ts';

/** One thing the Preview tab can show: the running app, a sub-thread's preview or a shared HTML file. */
export type OutputTarget = {
    id: string;
    kind: 'app' | 'thread' | 'file' | 'choice';
    title: string;
    host: string | null;
    threadId: string | null;
    /** The preview state of an app; null for a file. */
    state: string | null;
    file: SharedFile | null;
    version: number;
};

/** The newest version number of a shared file; the first version is the card itself. */
export function currentVersion(file: SharedFile): number {
    return file.versions.reduce((newest, entry) => Math.max(newest, entry.version), 1);
}

/** True for the current version, and for an earlier one whose bytes Yak kept. */
export function isVersionKept(file: SharedFile, version: number): boolean {
    return version === currentVersion(file) || (file.keptFromVersion !== null && version >= file.keptFromVersion);
}

function hostOf(url: string | null): string | null {
    if (url === null) {
        return null;
    }

    try {
        return new URL(url).host;
    } catch {
        return null;
    }
}

/** The states of a preview that a person can open; opening one that sleeps wakes it, and one that failed offers another try. */
const OPENABLE_STATES = ['ready', 'sandbox_asleep', 'waking_sandbox', 'waiting_for_slot', 'starting_dev_server', 'failing'];

export function isOpenable(state: string): boolean {
    return OPENABLE_STATES.includes(state);
}

/** A build has a branch, so its removed app comes back from there. The own app of an idea was never on a branch: a restore would bring a sandbox without it. */
function isRestorableBuild(target: ThreadPreviewTarget): boolean {
    return target.state === 'destroyed' && target.canRestore;
}

/** What the row of an idea calls an app in this state. */
export function appWords(state: string | null): string {
    switch (state) {
        case 'ready':
            return 'Running app';
        case 'sandbox_asleep':
            return 'Sleeping app';
        case 'destroyed':
            return 'Removed app';
        case 'failing':
            return 'App did not start';
        default:
            return 'App';
    }
}

/** The thread's own app first (when the repository has a preview manifest, and the thread has a repository at all), then each sub-thread's preview, then each shared HTML file, oldest first. An idea lists only the apps that open, and last, so that none of them is what shows by itself, those of its builds that can be restored. */
export function outputTargets(threadId: string, previewTargets: ThreadPreviewTarget[], sharedFiles: SharedFile[], hasRepository = true, isIdea = false): OutputTarget[] {
    const own = previewTargets.find((target) => target.threadId === threadId) ?? previewTargets[0];
    const others = previewTargets.filter((target) => target !== own && (!isIdea || isOpenable(target.state)));
    const removed = isIdea ? previewTargets.filter((target) => target !== own && isRestorableBuild(target)) : [];
    const reports = sharedFiles.filter((candidate) => candidate.kind === 'report');
    const targets: OutputTarget[] = [];
    // Without a preview manifest or a repository there is no app to run: the own app only stands in while there is nothing else to show.
    const lacksApp = isIdea ? own !== undefined && !isOpenable(own.state) : !hasRepository;
    const hasNoApp = (own?.state === 'no_manifest' && reports.length > 0) || (lacksApp && reports.length + others.length > 0);

    if (own !== undefined && !hasNoApp) {
        targets.push({ id: 'app', kind: 'app', title: own.title, host: hostOf(own.url), threadId: own.threadId, state: own.state, file: null, version: 1 });
    }

    const threadTarget = (target: ThreadPreviewTarget): OutputTarget => ({ id: `thread:${target.threadId}`, kind: 'thread', title: target.title, host: hostOf(target.url), threadId: target.threadId, state: target.state, file: null, version: 1 });
    targets.push(...others.map(threadTarget));

    for (const file of reports) {
        targets.push({ id: `file:${file.id}`, kind: 'file', title: file.name, host: null, threadId: null, state: null, file, version: currentVersion(file) });
    }

    targets.push(...removed.map(threadTarget));

    return targets;
}

/**
 * What the picker lists while two pages wait for a pick: both open the same side by side view, so they are one entry
 * above the other files, in the order the picker draws them. The files come back on their own after the pick.
 */
export function pickerTargets(targets: OutputTarget[], choiceFileIds: string[]): OutputTarget[] {
    const isChoice = (target: OutputTarget): boolean => target.file !== null && choiceFileIds.includes(target.file.id);
    const first = targets.find(isChoice);

    if (first === undefined) {
        return targets;
    }

    return [...targets.filter((target) => target.kind !== 'file'), { ...first, kind: 'choice', title: 'Compare 2 designs' }, ...targets.filter((target) => target.kind === 'file' && !isChoice(target))];
}

/** The target with this id, or the first one when it is gone. */
export function targetFor(targets: OutputTarget[], id: string): OutputTarget {
    return targets.find((target) => target.id === id) ?? targets[0];
}

const SHARED_FOLDER = '.yak-artifacts/shared/';

/** The shared HTML file a sandbox path names, when the thread has a report of that name. */
export function sharedFileForPath(path: string, sharedFiles: SharedFile[]): SharedFile | null {
    const index = path.lastIndexOf(SHARED_FOLDER);

    if (index === -1 || (index > 0 && path[index - 1] !== '/')) {
        return null;
    }

    const name = path.slice(index + SHARED_FOLDER.length);

    return sharedFiles.find((file) => file.kind === 'report' && file.name === name) ?? null;
}
