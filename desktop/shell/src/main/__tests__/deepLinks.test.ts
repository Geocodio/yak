import { describe, expect, it } from 'vitest';
import { decideFragmentMove, deepLinkTarget, findInstallationForLink, findTabForTarget, fragmentScript, parseDeepLink } from '../links/deepLinks';

const id = '11111111-1111-4111-8111-111111111111';
const open = (query: string): string => `yak-desktop://open?${query}`;

describe('parseDeepLink', () => {
    it('reads the installation and the path', () => {
        expect(parseDeepLink(open(`installation=${id}&path=%2Fthreads%2Fabc12345`))).toEqual({ installation: id, path: '/threads/abc12345' });
    });

    it('opens the root when no path is given', () => {
        expect(parseDeepLink(open(`installation=${id}`))).toEqual({ installation: id, path: '/' });
    });

    it.each([
        ['a path without a slash', `installation=${id}&path=threads`],
        ['a protocol relative path', `installation=${id}&path=%2F%2Fevil.test`],
        ['an absolute url', `installation=${id}&path=https%3A%2F%2Fevil.test%2F`],
        ['a javascript url', `installation=${id}&path=javascript%3Aalert(1)`],
        ['a backslash', `installation=${id}&path=%2F%5Cevil.test`],
        ['a control character', `installation=${id}&path=%2Fa%0Ab`],
        ['a missing installation', 'path=%2Fthreads'],
        ['an installation with odd characters', 'installation=..%2F..&path=%2F'],
        ['a very long path', `installation=${id}&path=%2F${'a'.repeat(3000)}`],
    ])('refuses %s', (_name, query) => {
        expect(parseDeepLink(open(query))).toBeNull();
    });

    it('refuses another scheme or action', () => {
        expect(parseDeepLink(`https://open?installation=${id}`)).toBeNull();
        expect(parseDeepLink(`yak-desktop://other?installation=${id}`)).toBeNull();
        expect(parseDeepLink('nonsense')).toBeNull();
    });
});

describe('parseDeepLink with the address of a page', () => {
    const url = (address: string): string => open(`url=${encodeURIComponent(address)}`);

    it('reads the origin and the path, query and fragment', () => {
        expect(parseDeepLink(url('https://yak.example.test/threads/abc12345?tab=files#card-question'))).toEqual({
            origin: 'https://yak.example.test',
            path: '/threads/abc12345?tab=files#card-question',
        });
        expect(parseDeepLink(url('http://localhost:8000'))).toEqual({ origin: 'http://localhost:8000', path: '/' });
    });

    it.each([
        ['another scheme', 'javascript:alert(1)'],
        ['a file address', 'file:///etc/passwd'],
        ['a relative address', '/threads/abc12345'],
        ['credentials in the address', 'https://jane:secret@yak.example.test/'],
        ['a very long path', `https://yak.example.test/${'a'.repeat(3000)}`],
    ])('refuses %s', (_name, address) => {
        expect(parseDeepLink(url(address))).toBeNull();
    });
});

describe('findInstallationForLink', () => {
    const installations = [
        { id, url: 'https://yak.example.test' },
        { id: '22222222-2222-4222-8222-222222222222', url: 'https://acme.example.test/' },
    ];

    it('finds the installation by its id', () => {
        expect(findInstallationForLink(installations, { installation: id, path: '/' })?.url).toBe('https://yak.example.test');
    });

    it('finds the installation whose address has the origin of the link', () => {
        expect(findInstallationForLink(installations, { origin: 'https://acme.example.test', path: '/threads/a' })?.id).toBe('22222222-2222-4222-8222-222222222222');
    });

    it('finds nothing for an origin that is not signed in, nor for another scheme or port of a known host', () => {
        expect(findInstallationForLink(installations, { origin: 'https://evil.example.test', path: '/' })).toBeNull();
        expect(findInstallationForLink(installations, { origin: 'http://yak.example.test', path: '/' })).toBeNull();
        expect(findInstallationForLink(installations, { origin: 'https://yak.example.test:8443', path: '/' })).toBeNull();
    });
});

describe('deepLinkTarget', () => {
    it('joins the path to the installation', () => {
        expect(deepLinkTarget({ installation: id, path: '/threads/a?x=1' }, 'https://yak.example.test')).toBe('https://yak.example.test/threads/a?x=1');
    });
});

describe('findTabForTarget', () => {
    const tab = (idNumber: number, url: string, extra: Partial<{ installationId: string | null; preview: boolean }> = {}) => ({ id: idNumber, url, installationId: id, preview: false, ...extra });
    const target = 'https://yak.example.test/threads/abc12345#card-question';

    it('matches a tab of the thread whatever its fragment', () => {
        const tabs = [tab(1, 'https://yak.example.test/'), tab(2, 'https://yak.example.test/threads/abc12345#card-old')];
        expect(findTabForTarget(tabs, id, target)?.id).toBe(2);
        expect(findTabForTarget([tab(3, 'https://yak.example.test/threads/abc12345')], id, target)?.id).toBe(3);
    });

    it('does not match another thread, another query, another installation or a preview', () => {
        expect(findTabForTarget([tab(1, 'https://yak.example.test/threads/other')], id, target)).toBeUndefined();
        expect(findTabForTarget([tab(1, 'https://yak.example.test/threads/abc12345?x=1')], id, target)).toBeUndefined();
        expect(findTabForTarget([tab(1, 'https://yak.example.test/threads/abc12345', { installationId: 'other' })], id, target)).toBeUndefined();
        expect(findTabForTarget([tab(1, 'https://yak.example.test/threads/abc12345', { preview: true })], id, target)).toBeUndefined();
    });
});

describe('findTabForTarget trailing slashes', () => {
    it('ignores a trailing slash on either side', () => {
        const tab = { id: 1, url: 'https://yak.example.test/threads/abc12345/', installationId: id, preview: false };
        expect(findTabForTarget([tab], id, 'https://yak.example.test/threads/abc12345#card-question')?.id).toBe(1);
        expect(findTabForTarget([{ ...tab, url: 'https://yak.example.test/threads/abc12345' }], id, 'https://yak.example.test/threads/abc12345/#x')?.id).toBe(1);
    });
});

describe('fragmentScript', () => {
    it('sets the fragment, or fires hashchange when it is already set', () => {
        const script = fragmentScript('card-question');
        expect(script).toContain('"card-question"');
        expect(script).toContain("new HashChangeEvent('hashchange')");
        expect(script).toContain('window.location.hash = fragment');
    });
});

describe('decideFragmentMove', () => {
    it('puts the fragment in the address of a tab without a page, and tells a live page', () => {
        expect(decideFragmentMove(false, 'card-question')).toBe('address');
        expect(decideFragmentMove(true, 'card-question')).toBe('script');
        expect(decideFragmentMove(true, '')).toBe('none');
    });
});
