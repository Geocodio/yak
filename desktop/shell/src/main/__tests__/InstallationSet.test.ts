import { describe, expect, it } from 'vitest';
import { InstallationSet } from '../installations/InstallationSet';
import type { Installation, InstallationsAnswer } from '../quick/QuickLink';

const make = (id: string): Installation => ({ id, name: id, url: `https://${id}.example.test`, letter: 'Y', state: 'ready', previewHostSuffix: null });
const answer = (ids: string[], defaultInstallation: string | null = null): InstallationsAnswer => ({ installations: ids.map(make), defaultInstallation });

describe('InstallationSet', () => {
    it('picks the default first, then the first listed', () => {
        const set = new InstallationSet();
        expect(set.apply(answer(['a', 'b'], 'b')).added).toEqual(['a', 'b']);
        expect(set.active).toBe('b');
    });

    it('aRemovedInstallationIsReported', () => {
        const set = new InstallationSet();
        set.apply(answer(['a', 'b']));
        expect(set.apply(answer(['b']))).toEqual({ added: [], removed: ['a'] });
    });

    it('theActiveInstallationFallsBackToTheDefaultWhenRemoved', () => {
        const set = new InstallationSet();
        set.apply(answer(['a', 'b', 'c'], 'c'));
        set.switchTo('a');
        set.apply(answer(['b', 'c'], 'c'));
        expect(set.active).toBe('c');
    });

    it('noInstallationsLeavesNoActive', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        set.apply(answer([]));
        expect(set.active).toBeNull();
    });

    it('keeps everything when Yak Quick answers with an error', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.apply({ error: 'quickUnavailable' })).toEqual({ added: [], removed: [] });
        expect(set.all).toHaveLength(1);
    });

    it('does not switch to an unknown installation', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.switchTo('zzz')).toBe(false);
        expect(set.active).toBe('a');
    });

    it('finds an installation by origin', () => {
        const set = new InstallationSet();
        set.apply(answer(['a']));
        expect(set.forOrigin('https://a.example.test/threads')?.id).toBe('a');
        expect(set.forOrigin('https://evil.test/')).toBeNull();
    });
});
