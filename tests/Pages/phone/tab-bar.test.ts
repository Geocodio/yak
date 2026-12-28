import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';
import { boxOf, expectTouchTarget, phone } from './helpers.ts';

/** The start page of a person who has threads. */
const withThreads = (props: Yak['props']): void => {
    props.threadList = savedPage('threads/new').props.threadList;
};

/** The start page's own data is what the new-thread form asks for. */
const withForm = (props: Yak['props']): void => {
    const { repos, picker, defaultRepo } = savedPage('home/start').props;
    props.newThread = { repos, picker, defaultRepo, lastPicks: null };
};

const bar = (page: Page) => page.getByTestId('mobile-tab-bar');

test.describe('the bar at the bottom of a phone', () => {
    test.use(phone);

    test('stands on the bottom edge over the whole width, and the page ends above it', async ({ yak, page }) => {
        await yak.open('shell/repositories');
        const [box, content] = [await boxOf(bar(page)), await boxOf(page.getByTestId('app-content'))];

        expect([box.x, box.width]).toEqual([0, 390]);
        expect(box.y + box.height).toBeCloseTo(844, 1);
        expect(content.y + content.height).toBeLessThanOrEqual(box.y);
        await expectTouchTarget(bar(page).locator('a, button'));
    });

    test('Threads is the list of threads, and a second tap goes back to its top', async ({ yak, page }) => {
        await yak.open('home/start', (props) => {
            withThreads(props);
            const { threads } = props.threadList;
            props.threadList.threads = Array.from({ length: 40 }, (_, index) => ({ ...threads[0], id: `many${String(index).padStart(4, '0')}`, title: `Thread ${index}` }));
        });
        const tab = page.getByTestId('mobile-tab-tasks');
        await expect(tab).toHaveAttribute('aria-current', 'page');
        await expect(page.getByTestId('start-screen')).toHaveCount(0);
        const list = page.getByTestId('app-content').getByTestId('thread-list-panel');
        await expect(list.getByTestId('new-thread')).toHaveCount(0);

        const last = list.getByTestId('thread-row-many0039');
        await last.scrollIntoViewIfNeeded();
        await expect(list.getByTestId('thread-row-many0000')).not.toBeInViewport();
        const visits = yak.sentTo('GET', '/').length;
        await tab.click();
        await expect(list.getByTestId('thread-row-many0000')).toBeInViewport();
        // A new visit would start at the top as well, but it loads the page again.
        expect(yak.sentTo('GET', '/')).toHaveLength(visits);
    });

    test('the pull request of a merged row stands next to the face at the right, also in a wide list', async ({ yak, page }) => {
        await page.setViewportSize({ width: 669, height: 951 });
        await yak.open('home/start', (props) => {
            withThreads(props);
            const { threads } = props.threadList;
            props.threadList.collapsedGroups = [];
            props.threadList.merged = [{ ...threads[0], id: 'withpull', viewerState: 'merged', stateLine: 'Merged', children: [], starter: { key: 'user:2', name: 'Priya Shah', avatarUrl: null }, pullRequests: [{ number: 142, url: 'https://github.com/acme/app/pull/142', state: 'merged', ciStatus: 'passing', review: null }] }];
        });
        const list = page.getByTestId('app-content').getByTestId('thread-list-panel');
        const [number, face] = [await boxOf(list.getByTestId('thread-pull-requests-withpull')), await boxOf(list.getByTestId('thread-starter-withpull'))];

        expect(face.x - (number.x + number.width)).toBeLessThan(12);
        expect(face.x + face.width).toBeGreaterThan(640);
    });

    test('a person without threads gets the start page there', async ({ yak, page }) => {
        await yak.open('home/start', (props) => {
            withThreads(props);
            props.threadList.hasAnyThreads = false;
        });
        await expect(page.getByTestId('start-screen')).toBeVisible();
    });

    test('a person without GitHub has the list too, and the bar above it asks to connect', async ({ yak, page }) => {
        await yak.open('home/connect', withThreads);

        await expect(page.getByTestId('app-content').getByTestId('thread-list-panel')).toBeVisible();
        await expect(page.getByTestId('setup-bar')).toHaveAttribute('data-state', 'github-connect');
    });

    test('a phone that folds shows the list, and has what was typed when it unfolds again', async ({ yak, page }) => {
        await page.setViewportSize({ width: 951, height: 669 });
        await yak.open('home/start', withThreads);
        const input = page.getByTestId('start-thread-description');
        await input.fill('Half a thought');
        // The saved draft would bring the text back into a new field, but not what is picked and attached beside it.
        await input.evaluate((element) => element.setAttribute('data-first', ''));

        await page.setViewportSize({ width: 669, height: 951 });
        await expect(page.getByTestId('app-content').getByTestId('thread-list-panel')).toBeVisible();
        await expect(input).toBeHidden();

        await page.setViewportSize({ width: 951, height: 669 });
        await expect(input).toHaveValue('Half a thought');
        await expect(input).toHaveAttribute('data-first');
    });

    test('New thread opens its sheet before the server has answered', async ({ yak, page }) => {
        await yak.open('shell/repositories');
        let answer = (): void => {};
        const held = new Promise<void>((resolve) => (answer = resolve));
        yak.answer('GET', '/threads/new/form', async () => {
            await held;
            withForm(yak.props);
        });

        await page.getByTestId('tab-new-task').click();
        await expect(page.getByTestId('new-thread-loading')).toBeAttached();
        answer();
        await expect(page.getByTestId('start-thread-description')).toBeVisible();
        await expect(page.getByTestId('new-thread-loading')).toHaveCount(0);
    });

    test('New thread says when its form did not load, and Retry loads it', async ({ yak, page }) => {
        await yak.open('shell/repositories');
        yak.answer('GET', '/threads/new/form', { status: 500, body: 'Server Error' });
        await page.getByTestId('tab-new-task').click();
        const sheet = page.getByTestId('new-thread-dialog');
        await expect(sheet).toContainText('Could not load the form');

        yak.answer('GET', '/threads/new/form', () => withForm(yak.props));
        await sheet.getByRole('button', { name: 'Retry' }).click();
        await expect(page.getByTestId('start-thread-description')).toBeVisible();
    });
});
