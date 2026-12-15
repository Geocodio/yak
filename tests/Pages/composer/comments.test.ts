import { runInApp } from '../embed/helpers.ts';
import { savedEvents } from './helpers.ts';
import { as, expect, priya, test } from '../support/yak.ts';

const comments = '/threads/thread01/comments';
const people = [
    { id: 1, name: 'Jane Cooper', firstName: 'Jane', initials: 'JC', avatarUrl: null, colour: 1 },
    { id: 2, name: 'Priya Shah', firstName: 'Priya', initials: 'PS', avatarUrl: null, colour: 2 },
];
const input = (page: import('playwright/test').Page) => page.getByTestId('thread-composer-input');
const modeSwitch = (page: import('playwright/test').Page) => page.getByTestId('composer-mode-switch');
/** A private thread of the viewer's, shared with nobody. */
const keptPrivate = (props: { thread: { visibility: 'team' | 'private'; sharedWithCount: number } }): void => {
    props.thread.visibility = 'private';
    props.thread.sharedWithCount = 0;
};

test('shows no switch to a person alone in a private thread nobody else can see', async ({ yak, page }) => {
    await yak.open('thread/composer/idle', keptPrivate);

    await expect(input(page)).toHaveAttribute('placeholder', /Message Yak/);
    await expect(page.getByTestId('thread-send')).toHaveText('Send');
    await expect(modeSwitch(page)).toHaveCount(0);
    await expect(page.getByTestId('thread-comment')).toHaveCount(0);
    expect(yak.sent.filter((sent) => /\/(people|comments)/.test(sent.path))).toEqual([]);
});

test('shows the switch on a team thread before anyone else has worked in it or opened it', async ({ yak, page }) => {
    await yak.open('thread/composer/idle');

    await expect(page.getByTestId('thread-presence')).toHaveCount(0);
    await expect(modeSwitch(page)).toBeVisible();
    await page.getByTestId('composer-mode-comment').click();
    await input(page).pressSequentially('For whoever picks this up');
    await input(page).press('Enter');

    expect((await yak.waitForSent('POST', comments)).body).toMatchObject({ body: 'For whoever picks this up' });
    expect(yak.sentTo('POST', '/threads/thread01/messages')).toEqual([]);
});

test('shows the switch as icons beside an open panel, each naming its mode in a tooltip at once on hover', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await yak.open('thread/composer/idle', undefined, '/threads/thread01#panel=files');
    const comment = page.getByTestId('composer-mode-comment');
    await expect(comment).toBeVisible();

    expect((await comment.boundingBox())?.width ?? 0).toBeLessThan(32);
    await expect(page.getByRole('button', { name: 'Comment' })).toBeVisible();
    await comment.hover();
    await expect(page.getByRole('tooltip')).toHaveText('Comment: a note for the team that Yak does not act on', { timeout: 300 });
});

test.describe('in a shared thread', () => {
    test('shows the switch and sends a comment, which switches back to Ask Yak', async ({ yak, page }) => {
        await yak.open('thread/comments/shared');
        await expect(modeSwitch(page)).toBeVisible();
        await expect(page.getByTestId('composer-mode-ask')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('thread-comment').first()).toBeVisible();

        await page.getByTestId('composer-mode-comment').click();
        await expect(input(page)).toHaveAttribute('placeholder', 'Comment for the team. Yak reads it but does not act on it.');
        await expect(page.getByTestId('thread-send')).toHaveText('Comment');
        await expect(page.getByTestId('composer-model')).toHaveCount(0);

        await input(page).fill('Both of us should check the totals.');
        await input(page).press('Enter');

        const sent = await yak.waitForSent('POST', comments);
        expect(sent.body).toMatchObject({ body: 'Both of us should check the totals.' });
        expect(yak.sentTo('POST', '/threads/thread01/messages')).toEqual([]);
        await expect(page.getByTestId('composer-mode-ask')).toHaveAttribute('aria-pressed', 'true');
        await expect(input(page)).toHaveAttribute('placeholder', /Message Yak/);
    });

    test('explains only the first comment', async ({ yak, page }) => {
        await yak.open('thread/comments/shared');

        await expect(page.getByTestId('thread-comment')).toHaveCount(2);
        await expect(page.getByText('Yak reads this as context and does not act on it')).toBeVisible();
        await expect(page.getByTestId('thread-comment-explained')).toHaveCount(1);
    });

    test('mentions a teammate from the menu', async ({ yak, page }) => {
        await yak.open('thread/comments/shared');
        yak.answer('GET', '/threads/thread01/people', { json: { people } });

        await page.getByTestId('composer-mode-comment').click();
        await input(page).pressSequentially('Please check this @pr');
        await expect(page.getByTestId('mention-menu')).toBeVisible();
        await expect(page.getByTestId('mention-option-2')).toBeVisible();

        await input(page).press('Enter');
        await expect(input(page)).toHaveValue('Please check this @Priya Shah ');
        await input(page).press('Enter');

        expect((await yak.waitForSent('POST', comments)).body).toMatchObject({ body: 'Please check this @Priya Shah ' });
    });

    test('hides the attach control in comment mode', async ({ yak, page }) => {
        await yak.open('thread/comments/shared');
        await expect(page.getByTestId('attachment-button')).toBeVisible();

        await page.getByTestId('composer-mode-comment').click();

        await expect(page.getByTestId('attachment-button')).toHaveCount(0);
    });

    test('sends nothing when a comment still carries a file', async ({ yak, page }) => {
        await yak.open('thread/comments/shared');
        await page.getByTestId('attachment-input').setInputFiles({ name: 'trace.log', mimeType: 'text/plain', buffer: Buffer.from('Stack trace') });
        await expect(page.getByTestId('draft-attachment')).toHaveCount(1);

        await page.getByTestId('composer-mode-comment').click();
        await input(page).pressSequentially(' with a picture');
        await input(page).press('Enter');

        await expect(page.getByTestId('thread-composer-error')).toContainText('A comment cannot carry files. Remove them or switch to Ask Yak.');
        expect(yak.sentTo('POST', comments)).toEqual([]);
    });
});

test.describe('two people in one thread', () => {
    test('show the switch as soon as the other person is here, and shows who is writing a comment, never the text', async ({ yak, page, join, live }) => {
        const other = await join();
        await yak.open('thread/composer/idle', keptPrivate);
        await expect(modeSwitch(page)).toHaveCount(0);
        await other.open('thread/composer/idle', (props) => {
            keptPrivate(props);
            as(priya)(props);
        });

        await expect(modeSwitch(page)).toBeVisible();
        await expect(modeSwitch(other.page)).toBeVisible();

        await other.page.getByTestId('composer-mode-comment').click();
        await input(other.page).pressSequentially('secret remark');

        await expect(page.getByTestId('thread-typing')).toContainText('Priya is writing a comment');
        expect(JSON.stringify(live.whispers)).not.toContain('secret remark');
        expect(await page.evaluate(() => document.body.innerText)).not.toContain('secret remark');
    });

    test('keep a comment a comment when the other person leaves before it is sent', async ({ yak, page, join }) => {
        const other = await join();
        await yak.open('thread/composer/idle');
        await other.open('thread/composer/idle', as(priya));
        await expect(page.getByTestId('thread-presence')).toBeVisible();

        await page.getByTestId('composer-mode-comment').click();
        await input(page).pressSequentially('Only for the team');
        await other.page.goto('about:blank');

        await expect(page.getByTestId('thread-presence')).toHaveCount(0);
        await expect(page.getByTestId('thread-send')).toHaveText('Comment');
        await input(page).press('Enter');

        expect((await yak.waitForSent('POST', comments)).body).toMatchObject({ body: 'Only for the team' });
        expect(yak.sentTo('POST', '/threads/thread01/messages')).toEqual([]);
    });
});

test.describe('in the phone app', () => {
    test.use({ viewport: { width: 390, height: 844 } });
    test.beforeEach(async ({ page }) => runInApp(page));

    test('shows the comments of a teammate in the conversation at phone width', async ({ yak, page }) => {
        await yak.open('thread/embed/conversation');
        for (const comment of savedEvents('comments/shared', 'comment')) {
            yak.append('comment', comment.data);
        }

        await expect(page.getByTestId('thread-comment')).toHaveCount(2);
        await expect(page.getByTestId('thread-comment').first()).toBeVisible();
        await expect.poll(() => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    });
});
