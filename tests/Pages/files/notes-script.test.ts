import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test, type Yak } from '../support/yak.ts';
import { appHtml } from './helpers.ts';
import type { Page } from 'playwright/test';

/*
 * public/yak-notes.js runs inside the page of a shared file or of the running app and talks to the dashboard by
 * messages. Here the page is the top window, so the messages that the script sends to its parent arrive at the window
 * itself, where a collector records them: the same messages that the dashboard reads.
 */
const root = join(import.meta.dirname, '../../..');
const notesScript = readFileSync(join(root, 'public/yak-notes.js'), 'utf8');
const board = readFileSync(join(root, 'tests/Fixtures/shared-files/deal-board.html'), 'utf8');
const collector = '<script>window.__got = []; window.addEventListener("message", function (event) { window.__got.push(event.data); });</script>';
const eventsToBlock = [
    'click', 'dblclick', 'contextmenu', 'auxclick', 'pointerdown', 'pointerup', 'pointerover', 'pointerout', 'pointerenter', 'pointerleave', 'pointermove',
    'mousedown', 'mouseup', 'mouseover', 'mouseout', 'mouseenter', 'mouseleave', 'mousemove',
];

type Message = Record<string, any>; // eslint-disable-line @typescript-eslint/no-explicit-any

/** The board the way the server serves it for notes: the script is inline and first in head. The collector runs before it, so its first message is caught too. */
async function openBoard(yak: Yak, page: Page): Promise<void> {
    yak.answer('GET', '/board', { body: board.replace('<meta charset="utf-8">', `<meta charset="utf-8">${collector}<script>${notesScript}</script>`), contentType: 'text/html' });
    await page.goto('/board');
    await expect.poll(() => messages(page, 'yak.notes.ready')).toHaveLength(1);
}

/** The yak.notes messages that arrived since the last clear. The mode, track and scrollTo messages are the dashboard's own, sent to the script. */
function messages(page: Page, type?: string): Promise<Message[]> {
    return page.evaluate((wanted) => {
        const all = (window as unknown as { __got: Message[] }).__got.filter((message) => message && typeof message.type === 'string' && message.type.startsWith('yak.notes.') && !['yak.notes.mode', 'yak.notes.track', 'yak.notes.scrollTo'].includes(message.type));

        return wanted === undefined ? all : all.filter((message) => message.type === wanted);
    }, type);
}

const clear = (page: Page) => page.evaluate(() => void ((window as unknown as { __got: Message[] }).__got.length = 0));
const post = (page: Page, message: Message) => page.evaluate((value) => window.postMessage(value, '*'), message);
/** Everything the script has sent so far is in the list once a later message of the same window is there. */
const arrived = (page: Page) => page.evaluate(() => new Promise<void>((resolve) => {
    window.addEventListener('message', function last(event: MessageEvent) {
        if (event.data === 'last') {
            window.removeEventListener('message', last);
            resolve();
        }
    });
    window.postMessage('last', '*');
}));
const noteMode = async (page: Page, on: boolean) => {
    await post(page, { type: 'yak.notes.mode', on });
    // The script has switched when a click on the body is a pick, or no longer.
};

/** Counts every blocked event type on the Add deal button. */
const countOnButton = (page: Page) => page.evaluate((types) => {
    const counts: Record<string, number> = {};
    (window as unknown as { counts: typeof counts }).counts = counts;
    types.forEach((type) => {
        counts[type] = 0;
        document.getElementById('add-deal')!.addEventListener(type, () => counts[type]++);
    });
}, eventsToBlock);
const counts = (page: Page) => page.evaluate(() => (window as unknown as { counts: Record<string, number> }).counts);
const scrollableHeight = (page: Page) => page.evaluate(() => Math.max(0, document.documentElement.scrollHeight - window.innerHeight));

test('says ready once after the page loaded', async ({ yak, page }) => {
    await openBoard(yak, page);

    expect(await messages(page, 'yak.notes.ready')).toEqual([{ type: 'yak.notes.ready', version: 1 }]);
});

test('in note mode the page\'s own handlers see none of the pointer and mouse events', async ({ yak, page }) => {
    await openBoard(yak, page);
    await countOnButton(page);
    await noteMode(page, true);
    // A pick through a click on the body proves that note mode is on before the blocked events are tried.
    await clear(page);
    await page.evaluate(() => document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
    await expect.poll(() => messages(page, 'yak.notes.pick')).toHaveLength(1);

    await page.evaluate((types) => types.forEach((type) => document.getElementById('add-deal')!.dispatchEvent(new Event(type, { bubbles: true, cancelable: true }))), eventsToBlock);

    expect(Object.values(await counts(page))).toEqual(eventsToBlock.map(() => 0));
});

test('in note mode a real click reaches no handler and an input does not take focus', async ({ yak, page }) => {
    await openBoard(yak, page);
    await countOnButton(page);
    await noteMode(page, true);
    await expect.poll(async () => {
        await page.click('#add-deal');

        return (await messages(page, 'yak.notes.pick')).length;
    }).toBeGreaterThan(0);

    await page.click('#search');

    expect(Object.values(await counts(page)).every((count) => count === 0)).toBe(true);
    await expect(page.locator('#count')).toHaveText('0');
    await expect(page.locator('#search')).not.toBeFocused();
});

test('outside note mode the page\'s own handlers run, and again once note mode is off', async ({ yak, page }) => {
    await openBoard(yak, page);
    await countOnButton(page);

    await page.click('#add-deal');

    await expect(page.locator('#count')).toHaveText('1');
    expect((await counts(page)).click).toBe(1);
    expect((await counts(page)).mousedown).toBe(1);
    // The page's own script ran too: the follow-ups are written by it.
    await expect(page.locator('li.followup')).toHaveCount(3);

    await noteMode(page, true);
    await clear(page);
    await page.evaluate(() => document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
    await expect.poll(() => messages(page, 'yak.notes.pick')).toHaveLength(1);
    await noteMode(page, false);
    await page.click('#add-deal');

    await expect(page.locator('#count')).toHaveText('2');
});

test('a pick names the element with a selector that finds it and its text without script or style', async ({ yak, page }) => {
    await openBoard(yak, page);
    await noteMode(page, true);
    await clear(page);

    await page.evaluate(() => document.querySelector('.cards')!.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));
    await expect.poll(() => messages(page, 'yak.notes.pick')).toHaveLength(1);
    const [pick] = await messages(page, 'yak.notes.pick');

    expect(pick.anchor.tag).toBe('div');
    // The data-yak-id of an element is written by the server into the kept copy; the fixture here has none.
    expect(pick.anchor.text).toMatch(/^Northwind FreightRenewal in March/);
    expect(pick.anchor.text).not.toContain('cardsReady');
    expect(pick.anchor.text).not.toContain('color: #123');
    expect(pick.anchor.text.length).toBeLessThanOrEqual(80);
    expect(pick.rect.width).toBeGreaterThan(0);
    expect(await page.evaluate((selector) => document.querySelector(selector) === document.querySelector('.cards'), pick.anchor.selector)).toBe(true);
});

test('a click on body gives the selector body', async ({ yak, page }) => {
    await openBoard(yak, page);
    await noteMode(page, true);
    await clear(page);

    await page.evaluate(() => document.body.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true })));

    await expect.poll(() => messages(page, 'yak.notes.pick')).toHaveLength(1);
    const [pick] = await messages(page, 'yak.notes.pick');
    expect([pick.anchor.selector, pick.anchor.tag]).toEqual(['body', 'body']);
});

test('reports a rect for a tracked anchor, and null after the element is removed', async ({ yak, page }) => {
    await openBoard(yak, page);
    await clear(page);

    await post(page, { type: 'yak.notes.track', anchors: [{ key: 'deal', anchor: { id: null, selector: '#add-deal', tag: 'button', text: 'Add deal' } }] });
    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items[0].rect?.width).toBeGreaterThan(0);

    await clear(page);
    await page.evaluate(() => document.getElementById('add-deal')!.remove());

    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items).toEqual([{ key: 'deal', rect: null }]);
});

test('finds an anchor by its text when its id is gone', async ({ yak, page }) => {
    await openBoard(yak, page);
    await clear(page);

    await post(page, { type: 'yak.notes.track', anchors: [{ key: 'card', anchor: { id: 'ygone', selector: '#nope', tag: 'h3', text: 'Meridian Clinics' } }] });

    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items[0].rect).toBeTruthy();
    const rect = (await messages(page, 'yak.notes.rects')).at(-1)!.items[0].rect;
    const expected = await page.evaluate(() => {
        const heading = [...document.querySelectorAll('h3')].find((element) => element.textContent === 'Meridian Clinics')!.getBoundingClientRect();

        return { x: heading.left + scrollX, y: heading.top + scrollY };
    });
    expect([rect.x, rect.y]).toEqual([expected.x, expected.y]);
});

test('a nested scroller moves the rects but sends no scroll', async ({ yak, page }) => {
    await openBoard(yak, page);
    await post(page, { type: 'yak.notes.track', anchors: [{ key: 'row', anchor: { id: null, selector: '.scroller > li:first-child', tag: 'li', text: 'Row 1' } }] });
    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items[0].rect?.y).toBeGreaterThan(0);
    const before = (await messages(page, 'yak.notes.rects')).at(-1)!.items[0].rect.y;
    await clear(page);

    await page.evaluate(() => void (document.querySelector('.scroller')!.scrollTop = 40));

    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items[0].rect.y).toBeLessThan(before);
    expect(await messages(page, 'yak.notes.scroll')).toEqual([]);
});

test('keeps reporting while the tab is hidden', async ({ yak, page }) => {
    await openBoard(yak, page);
    await page.evaluate(() => void (document.body.style.height = '3000px'));
    await post(page, { type: 'yak.notes.track', anchors: [{ key: 'deal', anchor: { id: null, selector: '#add-deal', tag: 'button', text: 'Add deal' } }] });
    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).length).toBeGreaterThan(0);
    await page.evaluate(() => {
        Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
        Object.defineProperty(document, 'hidden', { configurable: true, get: () => true });
        document.dispatchEvent(new Event('visibilitychange'));
    });
    await clear(page);

    await page.evaluate(() => window.scrollTo(0, 80));

    await expect.poll(async () => (await messages(page, 'yak.notes.scroll')).at(-1)).toMatchObject({ type: 'yak.notes.scroll', x: 0, y: 80, maxY: await scrollableHeight(page) });
    // The rects follow the scroll a moment later; they are not sent in the same step.
    await expect.poll(async () => (await messages(page, 'yak.notes.rects')).at(-1)?.items[0].rect.width).toBeGreaterThan(0);
});

test('scrollTo moves the document and only the document\'s own scroll is sent', async ({ yak, page }) => {
    await openBoard(yak, page);
    await page.evaluate(() => void (document.body.style.height = '3000px'));
    await clear(page);

    await post(page, { type: 'yak.notes.scrollTo', x: 0, y: 120 });

    await expect.poll(() => page.evaluate(() => window.scrollY)).toBe(120);
    await expect.poll(async () => (await messages(page, 'yak.notes.scroll')).at(-1)).toMatchObject({ type: 'yak.notes.scroll', x: 0, y: 120, maxY: await scrollableHeight(page) });
});

test('sends N and Escape, but not N typed into an input', async ({ yak, page }) => {
    await openBoard(yak, page);
    await clear(page);

    await page.evaluate(() => {
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'n', bubbles: true }));
        document.getElementById('search')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'n', bubbles: true }));
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'n', ctrlKey: true, bubbles: true }));
        document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
    });

    // Escape is only sent in note mode, so the first run names N alone.
    await expect.poll(() => messages(page, 'yak.notes.key')).toEqual([{ type: 'yak.notes.key', key: 'n' }]);

    await noteMode(page, true);
    await clear(page);
    await page.evaluate(() => document.body.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true })));

    await expect.poll(() => messages(page, 'yak.notes.key')).toEqual([{ type: 'yak.notes.key', key: 'Escape' }]);
});

test('reports the pointer only after the page asks for it', async ({ yak, page }) => {
    await openBoard(yak, page);
    await page.hover('#search');
    await page.hover('#add-deal');
    // The ready message came first; a pointer message would have followed the hover by now.
    await expect.poll(() => page.evaluate(() => (window as unknown as { __got: unknown[] }).__got.length)).toBeGreaterThan(0);
    expect(await messages(page, 'yak.notes.pointer')).toEqual([]);

    await post(page, { type: 'yak.notes.share', pointer: true });
    await page.hover('#search');
    await page.hover('#add-deal');

    await expect.poll(async () => (await messages(page, 'yak.notes.pointer')).at(-1)?.anchor.text).toBe('Add deal');
    const pointer = (await messages(page, 'yak.notes.pointer')).at(-1)!;
    expect([pointer.anchor.tag, pointer.mode]).toEqual(['button', 'point']);
    expect(pointer.x).toBeGreaterThanOrEqual(0);
    expect(pointer.x).toBeLessThanOrEqual(1);
    expect(pointer.y).toBeGreaterThanOrEqual(0);
    expect(pointer.y).toBeLessThanOrEqual(1);

    await post(page, { type: 'yak.notes.share', pointer: false });
    await clear(page);
    await page.hover('#search');
    await page.hover('#add-deal');
    await page.hover('#search');
    await expect(page.locator('#search')).toBeVisible();
    expect(await messages(page, 'yak.notes.pointer')).toEqual([]);
});

test('reports the pointer in note mode while the page gets no pointer events', async ({ yak, page }) => {
    await openBoard(yak, page);
    await countOnButton(page);
    await noteMode(page, true);
    await post(page, { type: 'yak.notes.share', pointer: true });

    await page.hover('#search');
    await page.hover('#add-deal');

    await expect.poll(async () => (await messages(page, 'yak.notes.pointer')).at(-1)?.anchor.text).toBe('Add deal');
    expect((await messages(page, 'yak.notes.pointer')).at(-1)!.mode).toBe('note');
    expect((await counts(page)).pointermove).toBe(0);
});

test('reports at most about 15 pointer messages a second', async ({ yak, page }) => {
    await openBoard(yak, page);
    await post(page, { type: 'yak.notes.share', pointer: true });
    await clear(page);

    // 40 moves, one every 25 ms: a second of movement.
    await page.evaluate(() => new Promise<void>((resolve) => {
        const target = document.getElementById('add-deal')!;
        let index = 0;
        const timer = setInterval(() => {
            target.dispatchEvent(new PointerEvent('pointermove', { bubbles: true, cancelable: true, clientX: 20 + index, clientY: 20 }));
            if (++index >= 40) {
                clearInterval(timer);
                resolve();
            }
        }, 25);
    }));

    await expect.poll(async () => (await messages(page, 'yak.notes.pointer')).length).toBeGreaterThan(5);
    expect((await messages(page, 'yak.notes.pointer')).length).toBeLessThanOrEqual(16);
});

test('sends the scrollable height after ready and on scroll', async ({ yak, page }) => {
    await openBoard(yak, page);

    await expect.poll(async () => (await messages(page, 'yak.notes.scroll'))[0]?.maxY).toBe(await scrollableHeight(page));

    await page.evaluate(() => void (document.body.style.height = '3000px'));
    await clear(page);
    await page.evaluate(() => window.scrollTo(0, 80));

    await expect.poll(async () => (await messages(page, 'yak.notes.scroll')).at(-1)?.y).toBe(80);
    const last = (await messages(page, 'yak.notes.scroll')).at(-1)!;
    expect(last.maxY).toBe(await scrollableHeight(page));
    expect(last.pageHeight).toBe(await page.evaluate(() => document.documentElement.scrollHeight));
    expect(last.maxY).toBeGreaterThan(1000);
});

test('reports the page when it starts, after pushState and after back, and nothing for a hash change', async ({ yak, page }) => {
    yak.answer('GET', '/contacts', { body: appHtml().replace('data-yak-parent="http://yak.test" ', ''), contentType: 'text/html' });
    await page.goto('/contacts');
    const lastLocation = async () => (await messages(page, 'yak.notes.location')).at(-1);
    await expect.poll(lastLocation).toEqual({ type: 'yak.notes.location', path: '/contacts' });

    await page.click('#open-northwind');
    await expect.poll(lastLocation).toEqual({ type: 'yak.notes.location', path: '/contacts/northwind?tab=calls' });

    await page.click('#go-back');
    await expect.poll(lastLocation).toEqual({ type: 'yak.notes.location', path: '/contacts' });

    await clear(page);
    await page.evaluate(() => void (window.location.hash = '#section'));
    await expect(page.locator('h1')).toBeVisible();
    expect(await messages(page, 'yak.notes.location')).toEqual([]);
});

test('posts only to the origin named in data-yak-parent', async ({ yak, page }) => {
    yak.answer('GET', '/contacts', { body: appHtml().replace('data-yak-parent="http://yak.test"', 'data-yak-parent="https://dashboard.example.test"'), contentType: 'text/html' });
    await page.goto('/contacts');
    await page.click('#open-northwind');
    await expect(page.locator('#page')).toHaveText('Northwind');

    expect(await messages(page)).toEqual([]);
});

test('posts to any origin when the tag names no parent, as a shared file does', async ({ yak, page }) => {
    await openBoard(yak, page);

    expect(await messages(page, 'yak.notes.ready')).toHaveLength(1);
});

test('says that a person fills in a field, from the first change until they leave it', async ({ yak, page }) => {
    await openBoard(yak, page);
    await page.evaluate(() => {
        const field = document.createElement('input');
        field.id = 'seats';
        document.body.prepend(field);
        // A change by the page itself is nobody's typing.
        field.dispatchEvent(new Event('input', { bubbles: true }));
    });
    await page.locator('#seats').click();
    await arrived(page);
    expect(await messages(page, 'yak.notes.typing')).toEqual([]);

    await page.keyboard.type('12');
    await expect.poll(() => messages(page, 'yak.notes.typing')).toEqual([{ type: 'yak.notes.typing', on: true }]);

    await page.locator('#seats').blur();
    await expect.poll(() => messages(page, 'yak.notes.typing')).toEqual([{ type: 'yak.notes.typing', on: true }, { type: 'yak.notes.typing', on: false }]);
});

test('a choice that leaves the field without the focus is not filling in', async ({ yak, page }) => {
    await openBoard(yak, page);
    await page.evaluate(() => {
        // Safari does not focus a box on a click; no leaving follows it.
        const box = document.createElement('input');
        box.type = 'checkbox';
        box.id = 'dark';
        box.addEventListener('mousedown', (event) => event.preventDefault());
        document.body.prepend(box);
    });
    await page.locator('#dark').click();
    await expect(page.locator('#dark')).toBeChecked();
    await expect(page.locator('#dark')).not.toBeFocused();

    await arrived(page);
    expect(await messages(page, 'yak.notes.typing')).toEqual([]);
});

/** What the script says about a page that has been open for a while: one entry for each time it became empty or not. */
async function emptyReports(yak: Yak, page: Page, body: string): Promise<Message[]> {
    yak.answer('GET', '/plain', { body: `<html><head>${collector}<script>${notesScript}</script></head><body>${body}</body></html>`, contentType: 'text/html' });
    await page.clock.install();
    await page.goto('/plain');
    await expect.poll(() => messages(page, 'yak.notes.ready')).toHaveLength(1);
    await page.clock.fastForward(6000);
    await arrived(page);

    return messages(page, 'yak.notes.empty');
}

const pagesWithoutText = {
    'an empty mount point': { body: '<div id="app"></div>', isEmpty: true },
    'a box without a look of its own': { body: '<div style="height: 200px"></div>', isEmpty: true },
    'a canvas': { body: '<canvas width="200" height="200"></canvas>', isEmpty: false },
    'an svg': { body: '<svg width="200" height="200"><circle cx="50" cy="50" r="40"/></svg>', isEmpty: false },
    'a coloured box': { body: '<div style="height: 200px; background: teal"></div>', isEmpty: false },
};

for (const [name, { body, isEmpty }] of Object.entries(pagesWithoutText)) {
    test(`a page with only ${name} is ${isEmpty ? 'empty' : 'drawn'}`, async ({ yak, page }) => {
        expect(await emptyReports(yak, page, body)).toEqual(isEmpty ? [{ type: 'yak.notes.empty', on: true, error: null }] : []);
    });
}

const failingScripts = {
    'a thrown error': { script: "throw new TypeError('deals is undefined')", error: /TypeError: deals is undefined$/ },
    'a rejected promise': { script: "Promise.reject(new TypeError('deals is undefined'))", error: /^TypeError: deals is undefined$/ },
    'only the first of two errors': { script: "setTimeout(() => { throw new Error('second: deals is undefined') }); throw new TypeError('deals is undefined')", error: /TypeError: deals is undefined$/ },
};

for (const [name, { script, error }] of Object.entries(failingScripts)) {
    test(`an empty page is reported with ${name}`, async ({ yak, page }) => {
        yak.expectedErrors = /deals is undefined/;

        const reports = await emptyReports(yak, page, `<div id="app"></div><script>${script}</script>`);

        expect(reports).toEqual([{ type: 'yak.notes.empty', on: true, error: expect.stringMatching(error) }]);
    });
}
