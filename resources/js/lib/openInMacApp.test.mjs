import assert from 'node:assert/strict';
import { test } from 'node:test';
import { decideMacAppOffer, isMacBrowser, isStayingInTab, MAC_APP_CHOICE_KEY, macAppAddress, readMacAppChoice, saveMacAppChoice, stayInTab } from './openInMacApp.ts';

const safariOnMac = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
const base = { hasMacApp: true, userAgent: safariOnMac, navigationType: 'navigate', choice: null, isStayingInTab: false };

const fakeStorage = () => {
    const data = new Map();

    return { getItem: (key) => data.get(key) ?? null, setItem: (key, value) => void data.set(key, value), removeItem: (key) => void data.delete(key), data };
};

test('a person with the Mac app who has not chosen yet is asked', () => {
    assert.equal(decideMacAppOffer(base), 'ask');
});

test('after choosing the app, the page hands itself over', () => {
    assert.equal(decideMacAppOffer({ ...base, choice: 'app' }), 'open');
});

test('nothing happens after choosing the browser, without the Mac app, or after Continue in browser in this tab', () => {
    assert.equal(decideMacAppOffer({ ...base, choice: 'browser' }), 'none');
    assert.equal(decideMacAppOffer({ ...base, choice: 'app', hasMacApp: false }), 'none');
    assert.equal(decideMacAppOffer({ ...base, choice: 'app', isStayingInTab: true }), 'none');
});

test('another computer and the apps own windows never get the offer', () => {
    assert.equal(decideMacAppOffer({ ...base, userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0' }), 'none');
    assert.equal(decideMacAppOffer({ ...base, userAgent: `${safariOnMac} YakDesktop/0.1.1` }), 'none');
    assert.equal(decideMacAppOffer({ ...base, userAgent: `${safariOnMac} YakApp/2.0` }), 'none');
});

test('a reload or a step back in the browser stays in the browser', () => {
    assert.equal(decideMacAppOffer({ ...base, choice: 'app', navigationType: 'reload' }), 'none');
    assert.equal(decideMacAppOffer({ ...base, choice: 'app', navigationType: 'back_forward' }), 'none');
});

test('the address carries the whole page address for the app', () => {
    assert.equal(
        macAppAddress('https://yak.example.test/threads/abc?tab=files#card-1'),
        'yak-desktop://open?url=https%3A%2F%2Fyak.example.test%2Fthreads%2Fabc%3Ftab%3Dfiles%23card-1',
    );
});

test('the choice is saved under its key and read back; anything else reads as no choice', () => {
    const storage = fakeStorage();
    assert.equal(readMacAppChoice(storage), null);
    saveMacAppChoice(storage, 'app');
    assert.equal(storage.data.get(MAC_APP_CHOICE_KEY), 'app');
    assert.equal(readMacAppChoice(storage), 'app');
    storage.setItem(MAC_APP_CHOICE_KEY, 'maybe');
    assert.equal(readMacAppChoice(storage), null);
});

test('staying in a tab is remembered', () => {
    const storage = fakeStorage();
    assert.equal(isStayingInTab(storage), false);
    stayInTab(storage);
    assert.equal(isStayingInTab(storage), true);
});

test('storage that throws or is missing never breaks the page', () => {
    const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); }, removeItem: () => { throw new Error('denied'); } };
    assert.equal(readMacAppChoice(broken), null);
    assert.doesNotThrow(() => saveMacAppChoice(broken, 'app'));
    assert.doesNotThrow(() => saveMacAppChoice(broken, null));
    assert.equal(isStayingInTab(broken), false);
    assert.doesNotThrow(() => stayInTab(null));
});

test('forgetting the choice makes the next page ask again', () => {
    const storage = fakeStorage();
    saveMacAppChoice(storage, 'browser');
    saveMacAppChoice(storage, null);
    assert.equal(readMacAppChoice(storage), null);
    assert.equal(decideMacAppOffer({ ...base, choice: readMacAppChoice(storage) }), 'ask');
});

test('only a browser on a Mac counts as a Mac browser', () => {
    assert.equal(isMacBrowser(safariOnMac), true);
    assert.equal(isMacBrowser(`${safariOnMac} YakDesktop/0.1.1`), false);
    assert.equal(isMacBrowser('Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/130.0'), false);
});
