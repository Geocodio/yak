import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { OPENING_NOTICE_DELAY_MS, OpeningNotice } from '../notices/OpeningNotice';
import type { NoticePage } from '../signIn/signInPolicy';

describe('OpeningNotice', () => {
    let kinds: Map<number, NoticePage>;
    let activeTabId: number;
    let opening: OpeningNotice;

    beforeEach(() => {
        vi.useFakeTimers();
        kinds = new Map();
        activeTabId = 1;
        opening = new OpeningNotice({
            show: (tabId, page) => kinds.set(tabId, page),
            remove: (tabId) => kinds.delete(tabId),
            kindOf: (tabId) => kinds.get(tabId),
            activeTabId: () => activeTabId,
        });
    });
    afterEach(() => vi.useRealTimers());

    it('aQuickPageShowsNoNotice', () => {
        opening.start(1);
        vi.advanceTimersByTime(OPENING_NOTICE_DELAY_MS - 1);
        opening.finish(1);
        vi.advanceTimersByTime(OPENING_NOTICE_DELAY_MS);
        expect(kinds.size).toBe(0);
    });

    it('aSlowPageShowsTheNoticeUntilItAppears', () => {
        opening.start(1);
        vi.advanceTimersByTime(OPENING_NOTICE_DELAY_MS);
        expect(kinds.get(1)).toBe('opening');
        opening.finish(1);
        expect(kinds.size).toBe(0);
    });

    it('aTabBehindShowsItOnlyOnceItIsInFront', () => {
        opening.start(2);
        vi.advanceTimersByTime(OPENING_NOTICE_DELAY_MS);
        expect(kinds.size).toBe(0);
        activeTabId = 2;
        opening.refresh(2);
        expect(kinds.get(2)).toBe('opening');
    });

    it('aNoticeThatSaysMoreStays', () => {
        opening.start(1);
        kinds.set(1, 'doesNotAnswer');
        vi.advanceTimersByTime(OPENING_NOTICE_DELAY_MS);
        opening.finish(1);
        expect(kinds.get(1)).toBe('doesNotAnswer');
    });

    it('aClickOnTryAgainIsAnsweredAtOnce', () => {
        opening.start(1, true);
        expect(kinds.get(1)).toBe('opening');
    });
});
