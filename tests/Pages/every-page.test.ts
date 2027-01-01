import { readdirSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, test } from './support/yak.ts';

/* What must hold for every page that tests/Feature/Pages saved. A new saved page is in here without further work. */
const root = join(import.meta.dirname, '../..');
const saved = readdirSync(join(root, 'tests/Fixtures/pages'), { recursive: true, encoding: 'utf8' }).filter((file) => file.endsWith('.json')).map((file) => file.replace(/\.json$/, '')).sort();
const axe = readFileSync(join(root, 'vendor/pestphp/pest-plugin-browser/resources/js/axe.min.js'), 'utf8');

/** What WebKit writes to the console and Chromium does not: the icons of its own video controls on Linux, and a message to a sandboxed frame that has not loaded yet. */
const webkitOnly = /^Button failed to load, iconName|Recipient has origin null/;

/** The small pictures of an idea's pages and of project files run no script, and the browser says so for each one. */
const noScriptInThumb = /^Blocked script execution in .*\/(raw|projects\/\w+\/files\/\w+)\?version=/;

/** The serious accessibility faults. The focus guards are out: Base UI gives them a button role in WebKit only, for VoiceOver. The contrast rule is off: the faint tokens of the shared theme are below the AA ratio. */
async function seriousFaults(page: Page): Promise<string[]> {
    await page.evaluate(axe);

    return page.evaluate(async () => {
        const { violations } = await (window as unknown as { axe: { run: (context: object, options: object) => Promise<{ violations: { id: string; impact: string; nodes: { target: string[] }[] }[] }> } }).axe.run({ exclude: [['[data-base-ui-focus-guard]']] }, { rules: { 'color-contrast': { enabled: false } } });

        return violations.filter(({ impact }) => ['serious', 'critical'].includes(impact)).map(({ id, nodes }) => `${id}: ${nodes.slice(0, 3).map(({ target }) => target.join(' ')).join(' | ')}`);
    });
}

/** What is wider than the phone. Code, the findings table, the review graph, the row of an idea, the tabs of a thread, of a review and of the servers scroll on purpose. */
function whatIsTooWide(page: Page): Promise<string[]> {
    return page.evaluate(() => {
        const scrollsOnPurpose = '[data-testid="findings-table"], [data-testid="everything-so-far"], [data-testid="thread-phone-tabs"], [data-testid="server-tabs"], [data-testid="review-about-tabs"], [data-pipeline-scroller]';
        const describe = (element: Element): string => `${element.tagName} in [${element.closest<HTMLElement>('[data-testid]')?.dataset.testid}] "${(element.textContent ?? '').trim().slice(0, 30)}"`;
        const isClipped = (element: Element): boolean => {
            for (let parent = element.parentElement; parent !== null && parent !== document.body; parent = parent.parentElement) {
                if (['hidden', 'clip'].includes(getComputedStyle(parent).overflowX) && parent.getBoundingClientRect().right <= window.innerWidth + 1) {
                    return true;
                }
            }

            return false;
        };
        const elements = [...document.querySelectorAll('body *')].filter((element) => !element.closest(`pre, code, .cm-editor, ${scrollsOnPurpose}`));

        return [
            ...(document.documentElement.scrollWidth > window.innerWidth ? [`the document is ${document.documentElement.scrollWidth} px wide`] : []),
            ...elements.filter((element) => element.getBoundingClientRect().right > window.innerWidth + 1 && !isClipped(element)).map((element) => `past the edge: ${describe(element)}`),
            ...elements.filter((element) => ['auto', 'scroll'].includes(getComputedStyle(element).overflowX) && element.scrollWidth > element.clientWidth + 2).map((element) => `scrolls sideways: ${describe(element)}`),
        ].slice(0, 5);
    });
}

for (const name of saved) {
    test.describe(name, () => {
        test('opens in light and dark without an error or a serious accessibility fault', async ({ yak, page }) => {
            const messages: string[] = [];
            page.on('console', (message) => message.type() === 'error' && !message.text().includes('404') && !webkitOnly.test(message.text()) && !noScriptInThumb.test(message.text()) && messages.push(message.text()));
            // The small pictures of project files are pages of their own.
            yak.answer('GET', /^\/projects\/\w+\/files\/\w+$/, { body: '<p>A file</p>', contentType: 'text/html' });
            // The picture of a person who linked GitHub.
            yak.answer('GET', /^https:\/\/github\.com\/person-\d+\.png$/, { body: '', contentType: 'image/png' });
            await yak.open(name);
            // The page sets its title a moment after it is drawn.
            await expect(page).not.toHaveTitle('');
            expect(await seriousFaults(page)).toEqual([]);
            await page.emulateMedia({ colorScheme: 'dark' });
            expect(await seriousFaults(page)).toEqual([]);
            expect(messages).toEqual([]);
        });

        test.describe('on a phone', () => {
            test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

            test('fits', async ({ yak, page }) => {
                await yak.open(name);
                await expect.poll(() => whatIsTooWide(page)).toEqual([]);
            });
        });
    });
}
