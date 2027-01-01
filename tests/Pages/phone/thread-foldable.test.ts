import { expect, savedPage, test } from '../support/yak.ts';
import { boxOf } from './helpers.ts';

/* The iPhone Duo: 466 px wide folded, 669 px unfolded and upright, 951 px unfolded on its side. */
const folded = { width: 466, height: 678 };
const upright = { width: 669, height: 902 };
const sideways = { width: 951, height: 620 };

test.describe('a thread on a phone that folds', () => {
    test.use({ viewport: sideways, isMobile: true, hasTouch: true });

    // Without motion the arrows on the divider are at their place at once, so a click cannot land where they were.
    test.beforeEach(({ page }) => page.emulateMedia({ reducedMotion: 'reduce' }));

    test('shows the conversation beside the files when it is unfolded on its side', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
        await expect(page.getByTestId('thread-phone-tabs')).toBeHidden();
        const composer = page.getByTestId('thread-composer');
        const files = page.getByTestId('files-view');
        // The panel slides in; its last place is what counts.
        await expect.poll(async () => (await boxOf(files)).x - (await boxOf(composer)).x - (await boxOf(composer)).width).toBeGreaterThanOrEqual(-0.5);
        expect((await boxOf(composer)).width).toBeGreaterThan(300);
        expect((await boxOf(files)).width).toBeGreaterThan(400);
        await expect(page.getByTestId('thread-title-edit')).toBeVisible();
    });

    test('gives the whole page to the view, whichever view is open, and back to both', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
        const dock = page.getByTestId('thread-dock');
        const composer = page.getByTestId('thread-composer');
        const editor = composer.locator('[contenteditable=true], textarea').first();
        const splitWidth = async () => (await boxOf(dock)).width;
        await expect.poll(splitWidth).toBeLessThan(600);
        await editor.fill('Half a message');

        await page.getByTestId('thread-dock-hide-thread').click();
        await expect.poll(splitWidth).toBeGreaterThan(860);
        await expect(page.getByTestId('thread-conversation')).toHaveAttribute('inert');
        await expect(page.getByTestId('thread-dock-show-thread')).toBeFocused();
        const arrow = await boxOf(page.getByTestId('thread-dock-show-thread'));
        expect(arrow.x).toBeGreaterThanOrEqual((await boxOf(dock)).x - 1);

        const toggles = page.getByTestId('thread-dock-toggles').getByRole('button');
        await expect(toggles).toHaveText(['Preview', 'Files1', 'Terminal']);
        for (const toggle of await toggles.all()) {
            if (await toggle.getAttribute('aria-pressed') === 'false') {
                await toggle.click();
            }
            await expect(toggle).toHaveAttribute('aria-pressed', 'true');
            await expect.poll(splitWidth).toBeGreaterThan(860);
        }

        await page.getByTestId('thread-dock-show-thread').click();
        await expect.poll(splitWidth).toBeLessThan(600);
        await expect(editor).toHaveText('Half a message');

        // A view that is closed at full size opens beside the thread the next time.
        await page.getByTestId('thread-dock-hide-thread').click();
        await toggles.last().click();
        await expect(dock).toBeHidden();
        await toggles.last().click();
        await expect(page.getByTestId('thread-dock-hide-thread')).toBeVisible();
        await expect.poll(splitWidth).toBeLessThan(600);
    });

    test('brings the hidden thread back for a command that goes to it', async ({ yak, page }) => {
        await yak.open('thread/families/board');
        const hide = async () => {
            await page.getByTestId('thread-dock-hide-thread').click();
            await expect(page.getByTestId('thread-conversation')).toHaveAttribute('inert');
        };
        await page.getByTestId('thread-dock-toggles').getByRole('button').first().click();
        await hide();
        await page.evaluate(() => window.dispatchEvent(new CustomEvent('yak:board-command', { detail: { command: 'next' } })));
        await expect(page.locator('[data-board-row-button]').first()).toBeFocused();
        await expect(page.getByTestId('thread-dock-hide-thread')).toBeVisible();

        await hide();
        await page.keyboard.press('ControlOrMeta+k');
        await page.getByTestId('app-palette').fill('focus the composer');
        await page.keyboard.press('Enter');
        await expect(page.getByTestId('thread-composer-input')).toBeFocused();
        await expect(page.getByTestId('thread-dock-hide-thread')).toBeVisible();
    });

    test('marks the arrow that brings the thread back once Yak needs the person', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification', undefined, '/threads/thread01#panel=files');
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByTestId('thread-dock-needs-you')).toBeVisible();
        await page.getByRole('button', { name: 'Show thread, Yak needs you' }).click();
        await expect(page.getByTestId('thread-dock-needs-you')).toHaveCount(0);
    });

    test('marks that arrow for a sign-in that only this person can do', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', undefined, '/threads/thread01#panel=files');
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByTestId('thread-dock-needs-you')).toBeVisible();
    });

    test('marks that arrow while a sub-thread asks this person', async ({ yak, page }) => {
        await yak.open('thread/families/stack', undefined, '/threads/thread01#panel=files');
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByTestId('thread-dock-needs-you')).toBeVisible();
    });

    test('shows no mark on that arrow for a question to somebody else', async ({ yak, page }) => {
        await yak.open('thread/conversation/question', ({ openQuestions }) => openQuestions.forEach((question) => (question.forName = 'Priya')), '/threads/thread01#panel=files');
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByRole('button', { name: 'Show thread', exact: true })).toBeVisible();
        await expect(page.getByTestId('thread-dock-needs-you')).toHaveCount(0);
    });

    test('shows no mark on that arrow while Yak needs nothing', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', undefined, '/threads/thread01#panel=files');
        await page.getByTestId('thread-dock-hide-thread').click();
        await expect(page.getByRole('button', { name: 'Show thread', exact: true })).toBeVisible();
        await expect(page.getByTestId('thread-dock-needs-you')).toHaveCount(0);
    });

    test('lets the review card scroll away with the thread, so the thread keeps the height', async ({ yak, page }) => {
        const { reviews } = savedPage('thread/reviews/state-tried').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { reviews }));
        const scroller = page.getByTestId('thread-conversation-scroller');
        const card = page.getByTestId('review-bar');
        await expect(card).toBeInViewport({ ratio: 0.99 });

        await scroller.evaluate((element) => element.scrollBy(0, -600));
        await expect(card).not.toBeInViewport();
        const [thread, composer] = [await boxOf(scroller), await boxOf(page.getByTestId('thread-composer'))];
        expect(composer.y - thread.y - thread.height).toBeLessThan(30);
    });

    test('keeps the review card of an older thread, which has no footer to scroll with', async ({ yak, page }) => {
        await yak.open('thread/reviews/state-tried', (props) => {
            props.isLegacy = true;
        });
        await expect(page.getByTestId('review-bar')).toBeInViewport({ ratio: 0.99 });
    });

    test('rests the message box as one line, which opens for a message and folds again', async ({ yak, page }) => {
        await yak.open('thread/conversation/long');
        const composer = page.getByTestId('thread-composer');
        const input = page.getByTestId('thread-composer-input');
        await expect(composer).toHaveAttribute('data-collapsed', 'true');
        const resting = (await boxOf(composer)).height;
        expect(resting).toBeLessThan(80);

        await input.click();
        await expect(page.getByTestId('thread-send')).toBeVisible();
        await expect.poll(async () => (await boxOf(composer)).height).toBeGreaterThan(resting + 50);
        // Not a tap on the title: that opens its field, which takes the focus a moment later.
        const tapOutside = () => page.getByTestId('thread-conversation-scroller').click({ position: { x: 5, y: 5 } });
        await input.fill('Half a message');
        await tapOutside();
        await expect(composer).toHaveAttribute('data-collapsed', 'false');

        await input.fill('');
        await tapOutside();
        await expect(composer).toHaveAttribute('data-collapsed', 'true');
    });

    test('scrolls the sub-thread tabs and the brief away with the first message', async ({ yak, page }) => {
        const { brief } = savedPage('thread/changes/child').props;
        const { messages, runs } = savedPage('thread/conversation/long').props;
        await yak.open('thread/phone/sub-thread', (props) => Object.assign(props, { brief, messages, runs }));
        const scroller = page.getByTestId('thread-conversation-scroller');
        await expect(scroller.getByTestId('child-brief')).not.toBeInViewport();

        await scroller.evaluate((element) => element.scrollTo(0, 0));
        await expect(scroller.getByTestId('child-brief')).toBeInViewport({ ratio: 0.99 });
        await expect(scroller.getByTestId('sibling-tab-thread02')).toBeInViewport({ ratio: 0.99 });
    });

    test('shows the tab of the open sub-thread when the row is too long', async ({ yak, page }) => {
        const stack = savedPage('thread/phone/sub-thread').answers?.['/threads/thread02/stack'];
        const others = Array.from({ length: 12 }, (_, index) => ({ ...stack.children[1], id: `other${index}`, name: `part-${index}` }));
        yak.answer('GET', '/threads/thread02/stack', { json: { ...stack, children: [...others, ...stack.children] } });
        await yak.open('thread/phone/sub-thread');
        await expect(page.getByTestId('sibling-tab-other0')).toBeAttached();
        await page.getByTestId('thread-conversation-scroller').evaluate((element) => element.scrollTo(0, 0));
        await expect(page.getByTestId('sibling-tab-thread02')).toBeInViewport({ ratio: 0.99 });
        await expect(page.getByTestId('sibling-tab-other0')).not.toBeInViewport();
    });

    test('keeps the header at two rows: the menu beside the title, the views and pull requests below', async ({ yak, page }) => {
        await yak.open('thread/families/pull-requests');
        const middleOf = async (testId: string) => {
            const { y, height } = await boxOf(page.getByTestId(testId));

            return y + height / 2;
        };
        const views = await middleOf('thread-dock-toggles');
        expect(await middleOf('thread-menu')).toBeLessThan(views - 20);
        expect(Math.abs((await middleOf('thread-header-pull-requests')) - views)).toBeLessThan(4);
    });

    test('keeps the whole title beside the thread list', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const title = page.getByTestId('thread-title-edit');
        await expect(title).toBeVisible();
        expect(await title.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
    });

    test('moves the buttons below the title where they would leave it no room beside the camera', async ({ yak, page, browserName }) => {
        test.skip(browserName !== 'chromium', 'Only Chromium can pretend to have safe areas.');
        const devtools = await page.context().newCDPSession(page);
        await devtools.send('Emulation.setSafeAreaInsetsOverride', { insets: { right: 84, bottom: 21 } });
        await yak.open('thread/reviews/state-ready', (props) => {
            props.thread.title = 'Add rate limit headers to every answer';
        });
        const title = page.getByTestId('thread-title-edit');
        const views = page.getByTestId('thread-dock-toggles');
        await expect(page.getByTestId('thread-header-pr')).toBeVisible();
        expect(await title.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
        const meta = await boxOf(page.getByTestId('thread-header-meta'));
        expect((await boxOf(views)).y).toBeGreaterThanOrEqual(meta.y + meta.height);
        const row = page.getByTestId('thread-header').locator('> :first-child');
        expect(await row.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

        await page.setViewportSize({ width: 1440, height: 800 });
        await expect.poll(async () => (await boxOf(views)).y - (await boxOf(title)).y).toBeLessThan(24);
    });

    test('offers Claim in the menu, and shares from the line below the title, where the first line has no room', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', (props) => {
            props.thread.canShare = true;
            props.thread.canClaim = true;
        });
        await expect(page.getByTestId('visibility-badge-below')).toBeVisible();
        await expect(page.getByTestId('visibility-badge')).toBeHidden();
        await expect(page.getByTestId('thread-claim')).toHaveCount(0);
        await page.getByTestId('thread-menu').click();
        await expect(page.getByTestId('thread-menu-claim')).toBeVisible();
        await page.keyboard.press('Escape');
        await page.getByTestId('visibility-badge-below').click();
        await expect(page.getByRole('dialog')).toBeVisible();

        await page.keyboard.press('Escape');
        await page.setViewportSize({ width: 1280, height: 768 });
        await expect(page.getByTestId('visibility-badge')).toBeVisible();
        await expect(page.getByTestId('visibility-badge-below')).toBeHidden();
        await expect(page.getByTestId('thread-claim')).toBeVisible();
    });

    test('keeps the typed text, and turns to tabs, when it is folded or held upright', async ({ yak, page }) => {
        await yak.open('thread/phone/changes');
        const input = page.getByTestId('thread-composer-input');
        await input.fill('Half a thought');

        for (const size of [upright, folded, sideways]) {
            await page.setViewportSize(size);
            await expect(input).toHaveValue('Half a thought');
            expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
        }

        await page.setViewportSize(folded);
        await input.blur();
        await expect(page.getByTestId('thread-phone-tabs')).toBeVisible();
    });
});

test('the navigation button of an upright fold stays below the status bar, which keeps every tap for itself', async ({ yak, page, browserName }) => {
    test.skip(browserName !== 'chromium', 'Only Chromium can pretend to have safe areas.');
    await page.setViewportSize({ width: 669, height: 951 });
    const devtools = await page.context().newCDPSession(page);
    await devtools.send('Emulation.setSafeAreaInsetsOverride', { insets: { top: 84, bottom: 21 } });
    await yak.open('thread/phone/finished');

    const button = page.getByTestId('mobile-nav-toggle');
    expect((await boxOf(button)).y).toBeGreaterThanOrEqual(84);
    await button.click();
    await expect(page.getByTestId('mobile-section-threads')).toBeVisible();
});

test.describe('a large phone on its side', () => {
    test.use({ viewport: { width: 956, height: 440 }, isMobile: true, hasTouch: true });

    test('keeps the wide layout clear of the camera and the home indicator', async ({ yak, page, browserName }) => {
        test.skip(browserName !== 'chromium', 'Only Chromium can pretend to have safe areas.');
        const devtools = await page.context().newCDPSession(page);
        await devtools.send('Emulation.setSafeAreaInsetsOverride', { insets: { left: 62, right: 62, bottom: 20 } });
        await yak.open('thread/phone/changes', (props) => {
            props.changelogPopout = { title: 'Example feature gamma', lineHtml: '<p>One point.</p>', imageUrl: null, link: null, moreCount: 0, releasedAt: '2026-12-12T00:00:00+00:00' };
        });

        expect((await boxOf(page.getByTestId('icon-rail'))).x).toBe(62);
        const [rail, person, menu, composer] = await Promise.all(['icon-rail', 'rail-user', 'thread-rail-toggle', 'thread-composer'].map((id) => boxOf(page.getByTestId(id))));
        expect(person.x).toBeGreaterThanOrEqual(rail.x);
        expect(person.y + person.height).toBeLessThanOrEqual(420);
        expect(menu.x + menu.width).toBeLessThanOrEqual(956 - 62);
        expect(composer.y + composer.height).toBeLessThanOrEqual(420.5);

        // The What's new card comes after a moment, beside the rail and not over its buttons.
        await page.clock.fastForward(2100);
        const card = page.getByTestId('whats-new');
        await expect.poll(async () => (await boxOf(card)).x).toBeGreaterThanOrEqual(rail.x + rail.width);
        await expect.poll(async () => (await boxOf(card)).y + (await boxOf(card)).height).toBeLessThanOrEqual(420.5);
    });

    test('shows the project beside the title, so the header leaves room for the composer', async ({ yak, page }) => {
        await yak.open('thread/phone/changes', (props) => {
            props.project = { current: { id: 'prjct001', name: 'Checkout redesign with a long name', tone: 1, isClosed: false }, canMove: true, question: null, offer: null, lastMoveId: null, position: { index: 1, total: 3, previousId: null, nextId: 'thread02' } };
        });

        const [project, title, composer] = await Promise.all(['thread-project', 'thread-title', 'thread-composer'].map((id) => boxOf(page.getByTestId(id))));
        expect(title.x).toBeGreaterThanOrEqual(project.x + project.width);
        expect(title.y).toBeLessThan(project.y + project.height);
        expect(title.width).toBeGreaterThan(80);
        expect(composer.y + composer.height).toBeLessThanOrEqual(440.5);
    });

    test('keeps the buttons of a question on the screen', async ({ yak, page }) => {
        await yak.open('thread/questions/clarification');
        const scroller = page.getByTestId('thread-conversation-scroller');

        for (const button of ['questions-cancel', 'questions-next']) {
            await expect(page.getByTestId(button)).toBeInViewport({ ratio: 1 });
        }

        await scroller.evaluate((element) => element.scrollTo(0, element.scrollHeight));
        await expect(page.getByTestId('questions-note')).toBeInViewport({ ratio: 1 });
        const [note, next] = [await boxOf(page.getByTestId('questions-note')), await boxOf(page.getByTestId('questions-next'))];
        expect(note.y + note.height).toBeLessThanOrEqual(next.y);
        // The card reaches around everything in it.
        const card = await boxOf(page.getByTestId('questions-form'));
        expect(card.y + card.height).toBeGreaterThanOrEqual(next.y + next.height);
    });
});
