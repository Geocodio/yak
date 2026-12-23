import { EventEmitter } from 'node:events';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { TabStatus } from '../bridge';
import { historyForWake, SLEEP_AFTER_MS, TabSleeper, type SleepView } from '../sleep/TabSleeper';

class FakePage extends EventEmitter {
    isGone = false;
    refusesToClose = false;
    /** What the page answers; undefined is a page of an older Yak, without the function. */
    yakCanSleep: (() => unknown) | undefined = () => true;
    isLoadingMainFrame = vi.fn(() => false);
    isCurrentlyAudible = vi.fn(() => false);
    isDevToolsOpened = vi.fn(() => false);
    isCrashed = vi.fn(() => false);
    /** Runs the script as the page would, so the question itself is tested. */
    executeJavaScript = vi.fn(async (script: string): Promise<unknown> => new Function('yakCanSleep', `return ${script}`)(this.yakCanSleep));
    entries = [{ title: 'Home', url: 'https://yak.example.test/' }, { title: 'Two', url: 'https://yak.example.test/threads/2' }];
    navigationHistory = { getAllEntries: () => this.entries, getActiveIndex: () => this.entries.length - 1 };

    isDestroyed(): boolean {
        return this.isGone;
    }

    close = vi.fn(() => {
        if (this.refusesToClose) {
            this.emit('will-prevent-unload');
            return;
        }
        this.isGone = true;
        this.emit('destroyed');
    });
}

describe('TabSleeper', () => {
    let now: number;
    let activeTabId: number;
    let status: TabStatus;
    let hasNotice: boolean;
    let page: FakePage;
    let onAsleep: ReturnType<typeof vi.fn<(tabId: number) => void>>;
    let sleeper: TabSleeper;

    beforeEach(() => {
        now = 0;
        activeTabId = 1;
        status = 'none';
        hasNotice = false;
        page = new FakePage();
        onAsleep = vi.fn<(tabId: number) => void>();
        const views = new Map([1, 2].map((tabId) => [tabId, { webContents: tabId === 2 ? page : new FakePage() } as unknown as SleepView]));
        sleeper = new TabSleeper({
            tabIds: () => [1, 2],
            viewOf: (tabId) => views.get(tabId),
            activeTabId: () => activeTabId,
            statusOf: () => status,
            hasNotice: () => hasNotice,
            now: () => now,
            onAsleep,
        });
    });

    async function pass(milliseconds: number): Promise<void> {
        await sleeper.check();
        now += milliseconds;
        await sleeper.check();
    }

    it('aTabHiddenForTenMinutesSleepsAndTheTabInFrontDoesNot', async () => {
        await pass(SLEEP_AFTER_MS - 1);
        expect(sleeper.isAsleep(2)).toBe(false);
        now += 1;
        await sleeper.check();
        expect(sleeper.isAsleep(2)).toBe(true);
        expect(sleeper.isAsleep(1)).toBe(false);
        expect(onAsleep).toHaveBeenCalledExactlyOnceWith(2);
    });

    it('aShortLookStartsTheTenMinutesOver', async () => {
        await pass(SLEEP_AFTER_MS - 1);
        sleeper.shown(2);
        await pass(SLEEP_AFTER_MS - 1);
        expect(sleeper.isAsleep(2)).toBe(false);
    });

    it.each<[string, () => void]>([
        ['works', () => (status = 'working')],
        ['shows a notice', () => (hasNotice = true)],
        ['still loads', () => page.isLoadingMainFrame.mockReturnValue(true)],
        ['plays sound', () => page.isCurrentlyAudible.mockReturnValue(true)],
        ['has its developer tools open', () => page.isDevToolsOpened.mockReturnValue(true)],
        ['has crashed', () => page.isCrashed.mockReturnValue(true)],
        ['holds something of the person', () => (page.yakCanSleep = () => false)],
        ['does not know the question', () => (page.yakCanSleep = undefined)],
        ['cannot answer', () => (page.yakCanSleep = () => { throw new Error('gone'); })],
        ['answers something else than yes', () => (page.yakCanSleep = () => 'yes')],
    ])('aTabThat %s staysAwake', async (_name, arrange) => {
        arrange();
        await pass(SLEEP_AFTER_MS);
        expect(page.close).not.toHaveBeenCalled();
        expect(sleeper.isAsleep(2)).toBe(false);
    });

    it('aTabThatNeedsThePersonMaySleepAndKeepsItsDot', async () => {
        status = 'needsYou';
        await pass(SLEEP_AFTER_MS);
        expect(sleeper.isAsleep(2)).toBe(true);
    });

    it('aPersonWhoComesBackWhileThePageAnswersKeepsThePage', async () => {
        page.executeJavaScript.mockImplementation(() => {
            activeTabId = 2;
            sleeper.shown(2);
            return Promise.resolve(true);
        });
        await pass(SLEEP_AFTER_MS);
        expect(page.close).not.toHaveBeenCalled();
    });

    it('aPageThatRefusesToUnloadIsAskedAgainAfterAnotherTenMinutes', async () => {
        page.refusesToClose = true;
        await pass(SLEEP_AFTER_MS);
        expect(sleeper.isAsleep(2)).toBe(false);
        await pass(SLEEP_AFTER_MS - 1);
        expect(page.close).toHaveBeenCalledTimes(1);
        page.refusesToClose = false;
        page.entries = [...page.entries, { title: 'Three', url: 'https://yak.example.test/threads/3' }];
        now += 1;
        await sleeper.check();
        expect(sleeper.isAsleep(2)).toBe(true);
        expect(sleeper.wake(2)).toEqual({ index: 2, entries: page.entries });
    });

    it('wakingGivesTheHistoryOnce', async () => {
        await pass(SLEEP_AFTER_MS);
        expect(sleeper.wake(2)).toEqual({ index: 1, entries: page.navigationHistory.getAllEntries() });
        expect(sleeper.isAsleep(2)).toBe(false);
        expect(sleeper.wake(2)).toBeUndefined();
    });

    it('aClosedTabIsForgottenAlsoWhileItsPageGoesAway', async () => {
        page.close.mockImplementation(() => sleeper.forget(2));
        await pass(SLEEP_AFTER_MS);
        page.emit('destroyed');
        expect(sleeper.isAsleep(2)).toBe(false);
        expect(onAsleep).not.toHaveBeenCalled();
    });
});

describe('historyForWake', () => {
    it('loadsTheAddressTheTabHasNowAndDropsTheSavedPageState', () => {
        const history = { index: 1, entries: [{ title: 'Home', url: 'https://yak.example.test/', pageState: 'old' }, { title: 'Two', url: 'https://yak.example.test/threads/2', pageState: 'old' }] };
        expect(historyForWake(history, 'https://yak.example.test/threads/2#card-question')).toEqual({
            index: 1,
            entries: [{ title: 'Home', url: 'https://yak.example.test/' }, { title: 'Two', url: 'https://yak.example.test/threads/2#card-question' }],
        });
    });
});
