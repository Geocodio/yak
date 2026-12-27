import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { addressFor, previewReferrerPolicy, previewSandbox, isDesktopSafari, isSandboxHeld, isTransitional, stepStatuses, widthFor, APP_NOTES_READY_MS, appNotesUnavailableReason, previewViewFor, textPageLanguage } from './previewState.ts';

const macSafari = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Safari/605.1.15';
const macChrome = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36';
const iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1';
const firefox = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10.15; rv:127.0) Gecko/20100101 Firefox/127.0';

test('desktop Safari is detected, other browsers keep the iframe', () => {
    assert.equal(isDesktopSafari(macSafari), true);
    assert.equal(isDesktopSafari(macChrome), false);
    assert.equal(isDesktopSafari(iphone), false);
    assert.equal(isDesktopSafari(firefox), false);
});

test('widths', () => {
    assert.equal(widthFor('phone'), 390);
    assert.equal(widthFor('tablet'), 768);
    assert.equal(widthFor('desktop'), '100%');
});

test('wake steps follow the state', () => {
    assert.deepEqual(stepStatuses('waking_sandbox'), ['active', 'pending', 'pending']);
    assert.deepEqual(stepStatuses('not_created'), ['active', 'pending', 'pending']);
    assert.deepEqual(stepStatuses('sandbox_asleep'), ['active', 'pending', 'pending']);
    assert.deepEqual(stepStatuses('starting_dev_server'), ['done', 'active', 'pending']);
    assert.deepEqual(stepStatuses('ready'), ['done', 'done', 'done']);
    assert.deepEqual(stepStatuses('failing'), ['pending', 'pending', 'pending']);
});

test('only waking states poll', () => {
    assert.equal(isTransitional('starting_dev_server'), true);
    assert.equal(isTransitional('not_created'), true);
    assert.equal(isTransitional('create_failed'), false);
    assert.equal(isTransitional('ready'), false);
    assert.equal(isTransitional('closed'), false);
});

test('a missing sandbox is held while the thread is blocked or nothing runs in it', () => {
    assert.equal(isSandboxHeld(null, 'working'), false);
    assert.equal(isSandboxHeld(null, 'readonly'), false);
    assert.equal(isSandboxHeld(null, 'stopped'), true);
    assert.equal(isSandboxHeld('usage_limit', 'working'), true);
});

test('the address keeps the host and takes the typed path', () => {
    assert.equal(addressFor('https://t-abc.yak.example.com/', '/orders/1042?x=1'), 'https://t-abc.yak.example.com/orders/1042?x=1');
    assert.equal(addressFor('https://t-abc.yak.example.com/', 'orders'), 'https://t-abc.yak.example.com/orders');
    assert.equal(addressFor('https://t-abc.yak.example.com/', '//evil.test/x'), 'https://t-abc.yak.example.com/evil.test/x');
});

test('an address path never leaves the preview host, whatever characters it carries', () => {
    const base = 'https://t-abc.yak.example.com/';

    for (const path of ['/\t/other.test/login', '/\n/other.test/login', '\\\t/other.test', '/\u0000/other.test', 'https://other.test/x', '/ok\r\n/x']) {
        assert.equal(new URL(addressFor(base, path)).origin, 'https://t-abc.yak.example.com', path);
    }
    assert.equal(addressFor(base, '/\t/other.test/login'), 'https://t-abc.yak.example.com/other.test/login');
});

test('the sandbox keeps the app working but blocks top navigation', () => {
    assert.equal(previewSandbox, 'allow-scripts allow-same-origin allow-forms allow-popups allow-modals allow-downloads');
    assert.equal(previewSandbox.includes('allow-top-navigation'), false);
    assert.equal(previewReferrerPolicy, 'no-referrer');
});

test('the frame applies the sandbox and the panel has no probe frame', () => {
    const frame = readFileSync(new URL('./PreviewFrame.tsx', import.meta.url), 'utf8');
    const panel = readFileSync(new URL('./PreviewPanel.tsx', import.meta.url), 'utf8');
    assert.ok(frame.includes('sandbox={previewSandbox}'));
    assert.ok(frame.includes('referrerPolicy={previewReferrerPolicy}'));
    assert.equal(panel.includes('<iframe'), false);
    assert.equal(panel.includes('preview-wake-probe'), false);
});

test('appNotesUnavailableReason names Safari first, then a script that did not start in time', () => {
    assert.equal(APP_NOTES_READY_MS, 5000);
    assert.equal(appNotesUnavailableReason({ isSafari: true, isReady: false, hasTimedOut: false }), 'safari');
    assert.equal(appNotesUnavailableReason({ isSafari: true, isReady: true, hasTimedOut: true }), 'safari');
    assert.equal(appNotesUnavailableReason({ isSafari: false, isReady: true, hasTimedOut: false }), null);
    assert.equal(appNotesUnavailableReason({ isSafari: false, isReady: true, hasTimedOut: true }), null);
    assert.equal(appNotesUnavailableReason({ isSafari: false, isReady: false, hasTimedOut: true }), 'not_ready');
    assert.equal(appNotesUnavailableReason({ isSafari: false, isReady: false, hasTimedOut: false }), null);
});

test('the preview view comes from the address, else from what was remembered', () => {
    assert.equal(previewViewFor('?view=requests', null), 'requests');
    assert.equal(previewViewFor('', 'requests'), 'requests');
    assert.equal(previewViewFor('?view=page', 'requests'), 'page');
    assert.equal(previewViewFor('', null), 'page');
    assert.equal(previewViewFor('?view=other', null), 'page');
});

test('a path that names a text file has a highlight language', () => {
    assert.equal(textPageLanguage('/pricing.md'), 'markdown');
    assert.equal(textPageLanguage('/api/plans.JSON?draft=1#top'), 'json');
    assert.equal(textPageLanguage('/feed.xml'), 'xml');
    assert.equal(textPageLanguage('/pricing'), null);
    assert.equal(textPageLanguage('/notes.md/edit'), null);
    assert.equal(textPageLanguage('/app.js'), null);
});
