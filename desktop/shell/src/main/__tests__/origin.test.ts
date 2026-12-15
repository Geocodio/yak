import { describe, expect, it } from 'vitest';
import { isPermissionAllowed, isSafeExternalUrl, isSameOrigin } from '../origin';

const APP = 'https://app.example.com';

describe('isSameOrigin', () => {
    it('accepts the app origin only', () => {
        expect(isSameOrigin(`${APP}/tickets/x`, APP)).toBe(true);
        expect(isSameOrigin('https://evil.example/login', APP)).toBe(false);
        expect(isSameOrigin('https://app.example.com.evil.example/', APP)).toBe(false);
        expect(isSameOrigin('http://app.example.com/', APP)).toBe(false);
    });

    it('rejects malformed and empty urls', () => {
        expect(isSameOrigin('not a url', APP)).toBe(false);
        expect(isSameOrigin('', APP)).toBe(false);
    });
});

describe('isSameOrigin with an opaque app origin', () => {
    it('never matches when either origin is "null"', () => {
        expect(isSameOrigin('data:text/html,hi', 'about:blank')).toBe(false);
        expect(isSameOrigin('file:///etc/hosts', 'about:blank')).toBe(false);
        expect(isSameOrigin('about:blank', 'about:blank')).toBe(false);
        expect(isSameOrigin('file:///a', 'file:///b')).toBe(false);
    });
});

describe('isSafeExternalUrl', () => {
    it('allows http, https and mailto', () => {
        expect(isSafeExternalUrl('http://example.test/')).toBe(true);
        expect(isSafeExternalUrl('https://example.test/')).toBe(true);
        expect(isSafeExternalUrl('mailto:a@example.test')).toBe(true);
    });

    it('refuses everything else', () => {
        for (const url of ['file:///etc/hosts', 'javascript:alert(1)', 'smb://host/share', 'custom-app://open', 'not a url', '']) {
            expect(isSafeExternalUrl(url)).toBe(false);
        }
    });
});

describe('isPermissionAllowed', () => {
    it('allows the two permissions for the app origin only', () => {
        expect(isPermissionAllowed('notifications', `${APP}/x`, APP)).toBe(true);
        expect(isPermissionAllowed('clipboard-sanitized-write', APP, APP)).toBe(true);
        expect(isPermissionAllowed('notifications', 'https://evil.example/', APP)).toBe(false);
        expect(isPermissionAllowed('media', APP, APP)).toBe(false);
        expect(isPermissionAllowed('geolocation', APP, APP)).toBe(false);
        expect(isPermissionAllowed('notifications', '', APP)).toBe(false);
    });

    it('allowsFullscreenForTheAppOriginAndItsPreviewHostsOnly', () => {
        const suffix = 'preview.example.test';
        expect(isPermissionAllowed('fullscreen', `${APP}/thread`, APP, suffix)).toBe(true);
        expect(isPermissionAllowed('fullscreen', 'https://one.preview.example.test/', APP, suffix)).toBe(true);
        expect(isPermissionAllowed('fullscreen', 'https://one.preview.example.test/', APP, null)).toBe(false);
        expect(isPermissionAllowed('fullscreen', 'https://evil.example/', APP, suffix)).toBe(false);
    });
});
