import { describe, expect, it } from 'vitest';
import { acceptTabStatus, isBridgeSender, isPreviewFrame, isTrustedSender, previewFrameFailure, parseTabStatus, withTabStatuses, type BridgeSender } from '../bridge';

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

describe('previewFrameFailure', () => {
    const preview = { name: 'yak-preview', isDirectChild: true };

    it('aFailedPreviewFrameIsReportedWithItsAddressAndReason', () => {
        expect(previewFrameFailure(preview, 'https://accounts.example.test/', -27, 'ERR_BLOCKED_BY_RESPONSE')).toEqual({ url: 'https://accounts.example.test/', code: -27, reason: 'ERR_BLOCKED_BY_RESPONSE' });
        expect(previewFrameFailure({ ...preview, name: 'yak-idea-page' }, 'https://a.test/', -102, 'ERR_CONNECTION_REFUSED')).not.toBeNull();
    });

    it('anAbortedLoadAFrameInsideTheAppAndAnyOtherFrameAreLeftOut', () => {
        expect(previewFrameFailure(preview, 'https://a.test/', -3, 'ERR_ABORTED')).toBeNull();
        expect(previewFrameFailure({ ...preview, isDirectChild: false }, 'https://a.test/', -27, 'ERR_BLOCKED_BY_RESPONSE')).toBeNull();
        expect(previewFrameFailure({ ...preview, name: '' }, 'https://a.test/', -27, 'ERR_BLOCKED_BY_RESPONSE')).toBeNull();
        expect(previewFrameFailure(null, 'https://a.test/', -27, 'ERR_BLOCKED_BY_RESPONSE')).toBeNull();
    });

    it('onlyThePagesOwnPreviewFrameCountsAsOneThatLoaded', () => {
        expect(isPreviewFrame(preview)).toBe(true);
        expect(isPreviewFrame({ ...preview, isDirectChild: false })).toBe(false);
        expect(isPreviewFrame({ ...preview, name: '' })).toBe(false);
        expect(isPreviewFrame(null)).toBe(false);
    });
});
