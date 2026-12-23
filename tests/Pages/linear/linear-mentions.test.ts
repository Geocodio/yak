import type { LinearIssuePreview } from '@/types/threads';
import { expect, test, type Yak } from '../support/yak.ts';

const previewPath = '/threads/thread01/linear-issues/ENG-1612/preview';
const mentions = { issueUrl: 'https://linear.app/acme/issue/', teamKeys: ['ENG'] };
const ticket: LinearIssuePreview = {
    identifier: 'ENG-1612', title: 'Client libraries: show the rate limit headers on every response', stateName: 'In Progress', stateType: 'started', priorityLabel: 'High', assigneeName: 'Jane Cooper', estimate: 3,
    labels: ['Area: Libraries', 'Feature'], excerpt: 'Each client library hides the response headers today, so a customer cannot see how many lookups are left before the limit resets.', createdAt: '2026-10-26T12:00:00Z', updatedAt: '2026-10-28T12:00:00Z',
};
const answer = (state: 'loading' | 'ready' | 'unreachable', data: LinearIssuePreview | null = null) => ({ json: { state, data, updatedAt: null, error: null } });

const openThread = (yak: Yak, linearMentions: typeof mentions | undefined = mentions) =>
    yak.open('thread/families/linear-tickets', (props) => {
        props.linearMentions = linearMentions;
        props.messages[0].bodyHtml = '<p>Read ENG-1612 (client libraries). Files stay UTF-8, and <code>ENG-1</code> is code.</p>';
    });

test.beforeEach(async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
});

test('a ticket name is a link, and hovering it shows the ticket once Linear answers', async ({ yak, page }) => {
    let asked = 0;
    await openThread(yak);
    yak.answer('GET', previewPath, () => (++asked === 1 ? answer('loading') : answer('ready', ticket)));

    const scroller = page.getByTestId('thread-conversation-scroller');
    const link = scroller.getByRole('link', { name: 'ENG-1612' }).first();
    await expect(link).toHaveAttribute('href', 'https://linear.app/acme/issue/ENG-1612');
    await expect(link).toHaveAttribute('target', '_blank');
    await expect(scroller.locator('a[data-linear-issue]', { hasText: /UTF|ENG-1$/ })).toHaveCount(0);

    await link.hover();
    const card = page.getByTestId('linear-issue-card');
    await expect(card.getByTestId('linear-issue-card-loading')).toBeVisible();
    await expect(card).toContainText(ticket.title);
    await expect(card).toContainText('In Progress');
    await expect(card).toContainText('High priority');
    await expect(card).toContainText('Jane Cooper');
    await expect(card).toContainText('3 points');
    await expect(card).toContainText('Area: Libraries');
    await expect(card).toContainText('Created Oct 26');

    // The card stays open while the pointer is on it, and goes once the pointer leaves.
    await card.getByText(ticket.title).hover();
    await expect(card.getByRole('link', { name: 'Open in Linear' })).toHaveAttribute('href', 'https://linear.app/acme/issue/ENG-1612');
    await page.mouse.move(5, 5);
    await expect(card).toBeHidden();
});

test('the card stays where it opened when the ticket arrives', async ({ yak, page }) => {
    let isAnswered = false;
    await openThread(yak);
    yak.answer('GET', previewPath, () => (isAnswered ? answer('ready', ticket) : answer('loading')));

    const link = page.getByTestId('thread-conversation-scroller').getByRole('link', { name: 'ENG-1612' }).first();
    // The loading card fits above the link here, and the full card does not.
    expect((await link.boundingBox())!.y).toBeLessThan(240);
    await link.hover();
    const card = page.getByTestId('linear-issue-card');
    await expect(card.getByTestId('linear-issue-card-loading')).toBeVisible();
    const isBelow = async () => (await card.boundingBox())!.y > (await link.boundingBox())!.y;
    expect(await isBelow()).toBe(true);
    isAnswered = true;
    await expect(card).toContainText(ticket.title);
    expect(await isBelow()).toBe(true);
});

test('keyboard focus opens the card and Escape closes it', async ({ yak, page }) => {
    await openThread(yak);
    yak.answer('GET', previewPath, answer('ready', { ...ticket, stateName: null, stateType: null, priorityLabel: null, assigneeName: null, estimate: null, labels: [], excerpt: '' }));

    const link = page.getByTestId('thread-conversation-scroller').getByRole('link', { name: 'ENG-1612' }).first();
    await expect(link).toBeVisible();
    await page.keyboard.press('Tab');
    await link.focus();
    const card = page.getByTestId('linear-issue-card');
    await expect(card).toContainText('Unassigned');
    await expect(link).toHaveAttribute('aria-describedby', (await card.getAttribute('id')) ?? 'none');

    await page.keyboard.press('Escape');
    await expect(card).toBeHidden();
    await expect(link).not.toHaveAttribute('aria-describedby');
});

test('the card says when Linear cannot be reached, and asks again', async ({ yak, page }) => {
    await openThread(yak);
    yak.answer('GET', previewPath, ({ query }) => (query.retry === '1' ? answer('ready', ticket) : answer('unreachable')));

    await page.getByTestId('thread-conversation-scroller').getByRole('link', { name: 'ENG-1612' }).first().hover();
    const card = page.getByTestId('linear-issue-card');
    await expect(card).toContainText('Could not reach Linear.');
    await card.getByRole('button', { name: 'Try again' }).click();
    await expect(card).toContainText(ticket.title);
});

test('the card says when Linear has no such ticket', async ({ yak, page }) => {
    await openThread(yak);
    yak.answer('GET', previewPath, answer('ready'));

    await page.getByTestId('thread-conversation-scroller').getByRole('link', { name: 'ENG-1612' }).first().hover();
    await expect(page.getByTestId('linear-issue-card')).toContainText('Yak cannot find this ticket in Linear.');
});

test('names stay text while the team keys are not known', async ({ yak, page }) => {
    await yak.open('thread/families/linear-tickets', (props) => {
        props.messages[0].bodyHtml = '<p>Read ENG-1612 first.</p>';
    });

    await expect(page.getByTestId('thread-conversation-scroller').getByText('Read ENG-1612 first.').first()).toBeVisible();
    await expect(page.locator('a[data-linear-issue]')).toHaveCount(0);
});
