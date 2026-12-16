import { describe, expect, it } from 'vitest';
import { dropUnknownInstallations, emptyPersistedWindow, sameOriginTabs, withInstallationTabs, type PersistedWindow } from '../persistence';

const ORIGIN = 'http://localhost:8080';

describe('sameOriginTabs', () => {
    it('keeps same-origin tabs untouched', () => {
        const data = { urls: [`${ORIGIN}/`, `${ORIGIN}/tickets/a`], activeIndex: 1 };

        expect(sameOriginTabs(data, ORIGIN)).toEqual(data);
    });

    it('drops foreign-origin tabs -- a saved prod session never leaks into dev', () => {
        const data = {
            urls: ['https://other.example.com/', `${ORIGIN}/tickets/a`, 'https://api.example.test/'],
            activeIndex: 0,
        };

        expect(sameOriginTabs(data, ORIGIN)).toEqual({ urls: [`${ORIGIN}/tickets/a`], activeIndex: 0 });
    });

    it('re-points the active index at the surviving active tab', () => {
        const data = {
            urls: ['https://elsewhere.test/', `${ORIGIN}/a`, `${ORIGIN}/b`],
            activeIndex: 2,
        };

        expect(sameOriginTabs(data, ORIGIN)).toEqual({ urls: [`${ORIGIN}/a`, `${ORIGIN}/b`], activeIndex: 1 });
    });

    it('returns an empty set when every tab is foreign', () => {
        const data = { urls: ['https://elsewhere.test/'], activeIndex: 0 };

        expect(sameOriginTabs(data, ORIGIN)).toEqual({ urls: [], activeIndex: 0 });
    });

    it('drops unparseable urls', () => {
        const data = { urls: ['not a url', `${ORIGIN}/a`], activeIndex: 1 };

        expect(sameOriginTabs(data, ORIGIN)).toEqual({ urls: [`${ORIGIN}/a`], activeIndex: 0 });
    });
});

describe('per installation tabs', () => {
    const first = '11111111-1111-4111-8111-111111111111';
    const second = '22222222-2222-4222-8222-222222222222';

    it('tabsAreSavedAndRestoredPerInstallation', () => {
        let data: PersistedWindow = { ...emptyPersistedWindow, activeInstallation: second };
        data = withInstallationTabs(data, first, { urls: ['https://one.example.test/a'], activeIndex: 0 });
        data = withInstallationTabs(data, second, { urls: ['https://two.example.test/a', 'https://two.example.test/b'], activeIndex: 1 });
        data = withInstallationTabs(data, first, { urls: ['https://one.example.test/c'], activeIndex: 0 });

        const restored = JSON.parse(JSON.stringify(data)) as PersistedWindow;

        expect(restored.installations[first].urls).toEqual(['https://one.example.test/c']);
        expect(restored.installations[second]).toEqual({ urls: ['https://two.example.test/a', 'https://two.example.test/b'], activeIndex: 1 });
        expect(restored.activeInstallation).toBe(second);
    });

    it('tabsOfARemovedInstallationAreDropped', () => {
        let data: PersistedWindow = { ...emptyPersistedWindow, activeInstallation: second };
        data = withInstallationTabs(data, first, { urls: ['https://one.example.test/'], activeIndex: 0 });
        data = withInstallationTabs(data, second, { urls: ['https://two.example.test/'], activeIndex: 0 });

        const kept = dropUnknownInstallations(data, [first]);

        expect(Object.keys(kept.installations)).toEqual([first]);
        expect(kept.activeInstallation).toBeNull();
    });
});
