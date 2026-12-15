import { describe, expect, it } from 'vitest';
import { deepLinkTarget, findTabForTarget, parseDeepLink } from '../links/deepLinks';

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
