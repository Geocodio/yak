import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';

const saved = 'thread/families/public-text-check';
const cli = 'cli00001';
const row = (page: Page) => page.getByTestId(`board-row-${cli}`);
const checks = (page: Page) => row(page).getByTestId('public-text-check');
const sendPath = (id: string) => `/threads/thread01/public-text/${id}/send`;
const leavePath = (id: string) => `/threads/thread01/public-text/${id}/leave-out`;
const brief = 'Retry a list upload up to three times when the API answers with status 503. Wait one second longer before each try.';

test('opens the row with the text that waits, the public badge, and the words of each check', async ({ yak, page }) => {
    await yak.open(saved);

    await expect(row(page).getByTestId('board-row-content')).toBeVisible();
    await expect(row(page).getByTestId('public-repo-badge').first()).toContainText('Public repo');
    await expect(row(page)).toContainText('Waits for you');
    await expect(checks(page)).toHaveCount(2);
    await expect(checks(page).nth(0)).toContainText('Check what goes to the public repo');
    await expect(checks(page).nth(0)).toContainText('This sub-thread sees only the text below. Remove anything private, because it can end up in the pull request.');
    await expect(checks(page).nth(0).getByTestId('public-text-input')).toHaveValue(brief);
    await expect(checks(page).nth(0).getByTestId('public-text-send')).toHaveText('Send and start');
    await expect(checks(page).nth(0)).toContainText('Leaving it out stops this part of the plan.');
    await expect(checks(page).nth(1)).toContainText('Check the message for acme/cli');
    await expect(checks(page).nth(1).getByTestId('public-text-send')).toHaveText('Send');
    await expect(checks(page).nth(1)).toContainText('Leaving it out only drops this message.');
    // The part is not running, so nothing offers to stop it.
    await expect(row(page).getByTestId('board-stop')).toHaveCount(0);
});

test('sends the text as the person edited it, and the focus goes back to the row', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', sendPath('chk00001'), () => {
        yak.props.board.rows.find((candidate: { threadId: string }) => candidate.threadId === cli).publicTextChecks.shift();
    });

    await checks(page).nth(0).getByTestId('public-text-input').fill('Retry a list upload three times on status 503.');
    await checks(page).nth(0).getByTestId('public-text-send').click();

    expect((await yak.waitForSent('POST', sendPath('chk00001'))).body).toEqual({ text: 'Retry a list upload three times on status 503.' });
    await expect(checks(page)).toHaveCount(1);
    await expect(row(page).getByTestId('board-row-toggle')).toBeFocused();
});

test('leaves a message out with one press', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', leavePath('chk00002'), () => {
        yak.props.board.rows.find((candidate: { threadId: string }) => candidate.threadId === cli).publicTextChecks.pop();
    });

    await checks(page).nth(1).getByTestId('public-text-leave-out').click();

    await yak.waitForSent('POST', leavePath('chk00002'));
    await expect(checks(page)).toHaveCount(1);
});

test('turns both buttons off while a request runs', async ({ yak, page }) => {
    await yak.open(saved);
    let release: () => void = () => {};
    const gate = new Promise<void>((resolve) => (release = resolve));
    yak.answer('POST', sendPath('chk00001'), async () => {
        await gate;
    });

    await checks(page).nth(0).getByTestId('public-text-send').click();

    await expect(checks(page).nth(0).getByTestId('public-text-send')).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-input')).toBeDisabled();
    release();
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeEnabled();
});

test('shows a refusal next to the buttons and keeps the typed text', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', sendPath('chk00001'), () => {
        yak.props.errors = { stack: 'This text was decided already.' };
    });

    await checks(page).nth(0).getByTestId('public-text-input').fill('My own words.');
    await checks(page).nth(0).getByTestId('public-text-send').click();

    await expect(checks(page).nth(0).getByTestId('public-text-error')).toHaveText('This text was decided already.');
    await expect(checks(page).nth(0).getByTestId('public-text-input')).toHaveValue('My own words.');
    await expect(checks(page).nth(0).getByTestId('public-text-send')).toBeEnabled();
});

test('says why empty or too long text cannot be sent, before the press', async ({ yak, page }) => {
    await yak.open(saved);
    const input = checks(page).nth(0).getByTestId('public-text-input');
    const send = checks(page).nth(0).getByTestId('public-text-send');

    await input.fill('   ');
    await expect(send).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-problem')).toContainText('Write the text to send, or leave it out.');
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeEnabled();

    await input.fill('x'.repeat(20005));
    await expect(send).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-problem')).toContainText('5 characters over the limit of 20,000');
});

test('keeps what the person typed when a live update changes the board, and shows the reason of a text that waits again', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.board!.rows.find((candidate) => candidate.threadId === cli)!.publicTextChecks[1].reason = 'The sub-thread was busy. Send it again.';
    });
    await expect(checks(page).nth(1).getByTestId('public-text-reason')).toHaveText('The sub-thread was busy. Send it again.');

    await checks(page).nth(0).getByTestId('public-text-input').fill('Typed by Jane.');
    yak.props.board.rows.find((candidate: { threadId: string }) => candidate.threadId === cli).publicTextChecks[0].text = 'Rewritten by the agent.';
    yak.props.board.rows.find((candidate: { threadId: string }) => candidate.threadId === cli).publicTextChecks.push({ id: 'chk00003', kind: 'message', text: 'A third text.', repo: 'acme/cli', reason: null });
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: 'a-check-changed' });

    await expect(checks(page)).toHaveCount(3);
    await expect(checks(page).nth(0).getByTestId('public-text-input')).toHaveValue('Typed by Jane.');
});

test('shows the text without buttons to a viewer who cannot decide, and says who does', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.canDrive = false;
        props.board!.rows.find((candidate) => candidate.threadId === cli)!.publicTextDecider = 'Jane Cooper';
    });

    await expect(checks(page).nth(0).getByTestId('public-text-readonly')).toHaveText(brief);
    await expect(checks(page).nth(0).getByTestId('public-text-decider')).toHaveText('Jane Cooper decides whether this is sent.');
    await expect(row(page).getByTestId('public-text-send')).toHaveCount(0);
    await expect(row(page).getByTestId('public-text-leave-out')).toHaveCount(0);
    await expect(row(page).getByTestId('public-text-input')).toHaveCount(0);
});

test('says on the row that sent text has not arrived yet', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        const target = props.board!.rows.find((candidate) => candidate.threadId === cli)!;
        target.publicTextChecks = [];
        target.state = 'working';
        target.stateText = 'Working';
        target.publicTextIsSentAndWaits = true;
    });

    await expect(row(page).getByTestId('board-row-line')).toHaveText('Sent, waits until the sub-thread can take it');
});

test('fits at phone width without a sideways scroll and keeps the buttons in reach', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open(saved);

    await expect(checks(page).nth(0)).toBeVisible();
    const send = checks(page).nth(0).getByTestId('public-text-send');
    await send.scrollIntoViewIfNeeded();
    await expect(send).toBeInViewport();
    expect((await send.boundingBox())!.height).toBeGreaterThanOrEqual(40);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    const box = await checks(page).nth(0).boundingBox();
    expect(box!.x + box!.width).toBeLessThanOrEqual(390);
});
