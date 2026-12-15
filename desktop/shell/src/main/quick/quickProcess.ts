import path from 'node:path';
import type { InstallationsAnswer } from './QuickLink';

export type Clock = { now: () => number; sleep: (milliseconds: number) => Promise<void> };

export const realClock: Clock = {
    now: () => Date.now(),
    sleep: (milliseconds) => new Promise((resolve) => setTimeout(resolve, milliseconds)),
};

const startWaitMs = 10_000;
const pollMs = 250;

export function quickSocketPath(home: string, quickBundleIdentifier: string): string {
    return path.join(home, 'Library', 'Application Support', quickBundleIdentifier, 'desktop.sock');
}

/** The embedded Yak Quick when packaged, `YAK_QUICK_APP` in development, otherwise nothing to start. */
export function quickAppPath(options: {
    isPackaged: boolean;
    resourcesPath: string;
    environment: Record<string, string | undefined>;
}): string | null {
    if (options.isPackaged) {
        return path.join(options.resourcesPath, '..', 'Library', 'LoginItems', 'Yak Quick.app');
    }
    return options.environment.YAK_QUICK_APP ?? null;
}

/** Only a login item the person never had is registered; one they turned off stays off. */
export function shouldRegisterLoginItem(status: string): boolean {
    return status === 'not-registered';
}

/**
 * Yak Quick counts as running when it answers on its socket; a missing or stale socket file does not answer.
 * When it does not, `start` runs once and the socket is probed until it answers or ten seconds have passed.
 */
export async function ensureQuickRunning(
    link: { installations: () => Promise<InstallationsAnswer> },
    start: () => Promise<void>,
    clock: Clock = realClock,
): Promise<'running' | 'unavailable'> {
    const answers = async (): Promise<boolean> => {
        const answer = await link.installations();
        return !('error' in answer && answer.error === 'quickUnavailable');
    };
    if (await answers()) {
        return 'running';
    }
    try {
        await start();
    } catch {
        return 'unavailable';
    }
    const deadline = clock.now() + startWaitMs;
    while (clock.now() < deadline) {
        await clock.sleep(pollMs);
        if (await answers()) {
            return 'running';
        }
    }
    return 'unavailable';
}
