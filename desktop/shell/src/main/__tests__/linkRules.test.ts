import { describe, expect, it } from 'vitest';
import { decideLink, installationPartition, routeLink } from '../links/linkRules';

const installation = { origin: 'https://yak.example.test', previewHostSuffix: 'preview.example.test' };

describe('decideLink', () => {
    it('keeps the installation origin in a tab', () => {
        expect(decideLink('https://yak.example.test/threads/abc', installation)).toBe('tab');
    });

    it('opens hosts below the preview suffix as preview tabs', () => {
        expect(decideLink('https://branch-1.preview.example.test/', installation)).toBe('previewTab');
        expect(decideLink('https://a.b.preview.example.test/x', installation)).toBe('previewTab');
    });

    it.each([
        'https://preview.example.test/',
        'https://preview.example.test.evil.test/',
        'https://evilpreview.example.test/',
        'https://other.example.test/',
        'http://branch-1.preview.example.test/',
        'javascript:alert(1)',
        'file:///etc/passwd',
        'not a url',
        '',
    ])('sends %s out', (url) => {
        expect(decideLink(url, installation)).toBe('external');
    });

    it('never makes a preview of an installation without a suffix', () => {
        expect(decideLink('https://branch-1.preview.example.test/', { ...installation, previewHostSuffix: null })).toBe('external');
    });
});

describe('routeLink', () => {
    const preview = 'https://branch-1.preview.example.test/page';
    const own = 'https://yak.example.test/auth/bounce';

    it('keeps the sign-in bounce in the tab, in both directions', () => {
        expect(routeLink('preview', 'redirect', own, installation)).toBe('stay');
        expect(routeLink('installation', 'redirect', preview, installation)).toBe('stay');
    });

    it('opens an installation tab for a click in a preview', () => {
        expect(routeLink('preview', 'click', own, installation)).toBe('tab');
    });

    it('opens a preview tab for a click in the installation', () => {
        expect(routeLink('installation', 'click', preview, installation)).toBe('previewTab');
    });

    it('sends everything foreign to the browser', () => {
        for (const kind of ['installation', 'preview'] as const) {
            for (const trigger of ['redirect', 'click', 'open'] as const) {
                expect(routeLink(kind, trigger, 'https://evil.test/', installation)).toBe('external');
            }
        }
    });

    it('lets a preview window.open only another preview, never an installation tab', () => {
        expect(routeLink('preview', 'open', preview, installation)).toBe('previewTab');
        expect(routeLink('preview', 'open', own, installation)).toBe('external');
    });

    it('keeps navigation inside the same kind', () => {
        expect(routeLink('installation', 'click', 'https://yak.example.test/x', installation)).toBe('stay');
        expect(routeLink('preview', 'click', preview, installation)).toBe('stay');
        expect(routeLink('installation', 'open', 'https://yak.example.test/x', installation)).toBe('tab');
    });
});

describe('partitions', () => {
    it('names one partition per installation', () => {
        expect(installationPartition('a')).not.toBe(installationPartition('b'));
    });
});
