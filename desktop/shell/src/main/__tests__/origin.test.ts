import { describe, expect, it } from 'vitest';
import { isSameOrigin } from '../origin';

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
