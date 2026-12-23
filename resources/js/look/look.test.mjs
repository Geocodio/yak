import assert from 'node:assert/strict';
import test from 'node:test';
import { changedParts, composeLook } from './look.ts';

const parts = {
    palettes: {
        forest: { css: '--bg:#0a120c;', bg: '#0a120c', side: 'dark' },
        'yak-light': { css: '--bg:#fbfbfc;', bg: '#fbfbfc', side: 'light' },
    },
    fonts: { plex: '', inter: '--font-sans:Inter;' },
};

test('a trial is put together like the server writes a saved look', () => {
    assert.deepEqual(composeLook({ theme: 'forest', font: 'inter', mode: 'light' }, parts), { theme: 'forest', font: 'inter', mode: 'light', css: 'html:root{--bg:#0a120c;--font-sans:Inter;}', side: 'dark', themeColor: '#0a120c' });
    assert.equal(composeLook({ theme: 'yak', font: 'plex', mode: 'light' }, parts).side, 'light');
    assert.deepEqual(composeLook({ theme: 'yak', font: 'inter', mode: 'system' }, parts), { theme: 'yak', font: 'inter', mode: 'system', css: 'html:root{--font-sans:Inter;}', side: null, themeColor: null });
    assert.equal(composeLook({ theme: 'yak', font: 'plex', mode: 'system' }, parts).css, '');
});

test('a save carries only the parts that changed', () => {
    assert.deepEqual(changedParts({ theme: 'yak', font: 'plex', mode: 'dark' }, { theme: 'forest', font: 'plex', mode: 'dark' }), { theme: 'forest' });
});
