import { describe, expect, it } from 'vitest';
import { decideLink, installationPartition, previewPartition } from '../links/linkRules';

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

describe('partitions', () => {
    it('keeps previews apart from the installation session', () => {
        expect(previewPartition('a')).not.toBe(installationPartition('a'));
        expect(previewPartition('a')).not.toBe(previewPartition('b'));
    });
});
