import { expect, it } from 'vitest';
import { decideFullscreenLayout } from '../fullscreenLayout';

const content = { width: 1000, height: 800 };

it('keepsTheStripAndPutsThePageBelowIt', () => {
    expect(decideFullscreenLayout({ content, isHtmlFullscreen: false, stripHeight: 40 })).toEqual({
        isStripVisible: true,
        page: { x: 0, y: 40, width: 1000, height: 760 },
    });
});

it('hidesTheStripAndFillsTheWindowInHtmlFullscreen', () => {
    expect(decideFullscreenLayout({ content, isHtmlFullscreen: true, stripHeight: 40 })).toEqual({
        isStripVisible: false,
        page: { x: 0, y: 0, width: 1000, height: 800 },
    });
});
