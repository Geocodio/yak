import { describe, expect, it } from 'vitest';
import { acceptTabStatus, isBridgeSender, isTabShown, isTrustedSender, parseTabStatus, withTabStatuses, type BridgeSender } from '../bridge';

const ORIGIN = 'https://yak.example.com';
const sender = (overrides: Partial<BridgeSender> = {}): BridgeSender => ({
    isMainFrame: true,
    url: `${ORIGIN}/threads/1`,
    tab: { id: 3, isPreview: false, installationOrigin: ORIGIN },
    ...overrides,
});

describe('the bridge', () => {
    it('acceptsTheInstallationsOwnPage', () => {
        expect(acceptTabStatus(sender(), 'needsYou')).toEqual({ tabId: 3, status: 'needsYou' });
    });

    it('aMessageFromAnotherOriginIsIgnored', () => {
        expect(acceptTabStatus(sender({ url: 'https://evil.example/threads/1' }), 'working')).toBeNull();
        expect(acceptTabStatus(sender({ url: 'https://yak.example.com.evil.example/' }), 'working')).toBeNull();
        expect(isTrustedSender('https://evil.example/', ORIGIN)).toBe(false);
    });

    it('aMessageFromAPreviewTabIsIgnored', () => {
        expect(acceptTabStatus(sender({ tab: { id: 4, isPreview: true, installationOrigin: ORIGIN } }), 'working')).toBeNull();
        expect(acceptTabStatus(sender({ url: 'https://preview-1.yak.example.com/' }), 'working')).toBeNull();
    });

    it('aMessageFromASubframeOrFromNoTabIsIgnored', () => {
        expect(acceptTabStatus(sender({ isMainFrame: false }), 'working')).toBeNull();
        expect(acceptTabStatus(sender({ tab: null }), 'working')).toBeNull();
    });

    it('restartIsRefusedForAPreviewAForeignPageAndASubframe', () => {
        expect(isBridgeSender(sender())).toBe(true);
        expect(isBridgeSender(sender({ tab: { id: 4, isPreview: true, installationOrigin: ORIGIN } }))).toBe(false);
        expect(isBridgeSender(sender({ url: 'https://evil.example/' }))).toBe(false);
        expect(isBridgeSender(sender({ isMainFrame: false }))).toBe(false);
        expect(isBridgeSender(sender({ tab: null }))).toBe(false);
    });

    it('anUnknownStatusIsIgnored', () => {
        for (const value of ['busy', '', null, undefined, 3, { toString: () => 'working' }]) {
            expect(parseTabStatus(value)).toBeNull();
            expect(acceptTabStatus(sender(), value)).toBeNull();
        }
    });

    it('theStripGetsTheDotForTheSendingTabOnly', () => {
        const statuses = new Map([[3, 'needsYou' as const]]);
        expect(withTabStatuses([{ id: 2 }, { id: 3 }], statuses)).toEqual([
            { id: 2, status: 'none' },
            { id: 3, status: 'needsYou' },
        ]);
    });
});

describe('isTabShown', () => {
    it('is shown only for the active tab of a visible, unminimized window', () => {
        const shown = { isActive: true, isWindowVisible: true, isWindowMinimized: false };
        expect(isTabShown(shown)).toBe(true);
        expect(isTabShown({ ...shown, isActive: false })).toBe(false);
        expect(isTabShown({ ...shown, isWindowVisible: false })).toBe(false);
        expect(isTabShown({ ...shown, isWindowMinimized: true })).toBe(false);
    });
});
