import { describe, expect, it } from 'vitest';
import { sameOriginTabs } from '../persistence';

const ORIGIN = 'http://localhost:8080';

describe('sameOriginTabs', () => {
    it('keeps same-origin tabs untouched', () => {
        const data = { urls: [`${ORIGIN}/`, `${ORIGIN}/tickets/a`], activeIndex: 1 };

        expect(sameOriginTabs(data, ORIGIN)).toEqual(data);
    });

    it('drops foreign-origin tabs -- a saved prod session never leaks into dev', () => {
        const data = {
            urls: ['https://other.example.com/', `${ORIGIN}/tickets/a`, 'https://api.geocodio.dev/'],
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
