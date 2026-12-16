import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import type { Page } from 'playwright/test';
import { expect, test, type Yak } from '../support/yak.ts';

const saved = 'thread/families/public-text-check';
const cli = 'cli00001';
const axe = readFileSync(join(import.meta.dirname, '../../../vendor/pestphp/pest-plugin-browser/resources/js/axe.min.js'), 'utf8');
const row = (page: Page) => page.getByTestId(`board-row-${cli}`);
const checks = (page: Page) => row(page).getByTestId('public-text-check');
const input = (page: Page, index: number) => checks(page).nth(index).getByTestId('public-text-input');
const send = (page: Page, index: number) => checks(page).nth(index).getByTestId('public-text-send');
const sendPath = (id: string) => `/threads/thread01/public-text/${id}/send`;
const leavePath = (id: string) => `/threads/thread01/public-text/${id}/leave-out`;
const brief = 'Retry a list upload up to three times when the API answers with status 503. Wait one second longer before each try.';
// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;
const cliRow = (props: Json): Json => props.board.rows.find((candidate: { threadId: string }) => candidate.threadId === cli);
const revisionOf = (yak: Yak, id: string): number => cliRow(yak.props).publicTextChecks.find((candidate: { id: string }) => candidate.id === id).revision;

/** The server writes the text again and tells every open page, as the agent does with a brief that still waits. */
async function rewrite(yak: Yak, id: string, text: string): Promise<void> {
    const check = cliRow(yak.props).publicTextChecks.find((candidate: { id: string }) => candidate.id === id);
    check.text = text;
    check.revision += 1;
    await announce(yak);
}

let events = 0;
async function announce(yak: Yak): Promise<void> {
    yak.append('thread', { status: 'open', sandboxState: 'running', runnerState: 'idle', blockedReason: null, showKey: `check-changed-${++events}` });
}

test('opens the row with the text that waits, the public badge, and the words of each check', async ({ yak, page }) => {
    await yak.open(saved);

    await expect(row(page).getByTestId('board-row-content')).toBeVisible();
    await expect(row(page).getByTestId('public-repo-badge').first()).toContainText('Public repo');
    await expect(row(page)).toContainText('Waits for you');
    await expect(checks(page)).toHaveCount(2);
    await expect(checks(page).nth(0)).toContainText('Check this brief before Yak starts');
    await expect(checks(page).nth(0)).toContainText('Yak wrote this brief from a private thread, and acme/cli is public. What you send can show up in a public pull request, so take out anything private first.');
    await expect(input(page, 0)).toHaveValue(brief);
    await expect(send(page, 0)).toHaveText('Send and start');
    await expect(checks(page).nth(0)).toContainText('Yak skips this sub-thread.');
    await expect(checks(page).nth(1)).toContainText('Check the message for acme/cli');
    await expect(send(page, 1)).toHaveText('Send');
    await expect(checks(page).nth(1)).toContainText('Leaving it out only drops this message.');
    await expect(row(page).getByTestId('board-stop')).toHaveCount(0);
    // Two checks on one row do not share a label.
    await expect(input(page, 0)).toHaveAccessibleName('Brief 1 of 2 for acme/cli');
    await expect(input(page, 1)).toHaveAccessibleName('Message 2 of 2 for acme/cli');
});

test('sends the text as the person edited it with the revision that they read, says so politely, and puts the focus back on the row', async ({ yak, page }) => {
    await yak.open(saved);
    const read = revisionOf(yak, 'chk00001');
    yak.answer('POST', sendPath('chk00001'), () => {
        cliRow(yak.props).publicTextChecks.shift();
    });

    await input(page, 0).fill('  Retry a list upload three times on status 503.  ');
    await send(page, 0).click();

    expect((await yak.waitForSent('POST', sendPath('chk00001'))).body).toEqual({ text: 'Retry a list upload three times on status 503.', revision: read });
    await expect(checks(page)).toHaveCount(1);
    await expect(row(page).getByTestId('board-row-toggle')).toBeFocused();
    await expect(row(page).getByRole('status')).toHaveText('Sent.');
});

test('leaves a message out with one press', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', leavePath('chk00002'), () => {
        cliRow(yak.props).publicTextChecks.pop();
    });

    await checks(page).nth(1).getByTestId('public-text-leave-out').click();

    await yak.waitForSent('POST', leavePath('chk00002'));
    await expect(checks(page)).toHaveCount(1);
    await expect(row(page).getByRole('status')).toHaveText('Left out.');
});

test('turns both buttons off while a request runs', async ({ yak, page }) => {
    await yak.open(saved);
    let release: () => void = () => {};
    const gate = new Promise<void>((resolve) => (release = resolve));
    yak.answer('POST', sendPath('chk00001'), async () => {
        await gate;
    });

    await send(page, 0).click();

    await expect(send(page, 0)).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeDisabled();
    await expect(input(page, 0)).toBeDisabled();
    release();
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeEnabled();
});

test('shows a refusal next to the buttons, keeps the typed text, and puts the focus back on the button that was pressed', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', sendPath('chk00001'), () => {
        yak.props.errors = { stack: 'This text was decided already.' };
    });

    await input(page, 0).fill('My own words.');
    await send(page, 0).click();

    await expect(checks(page).nth(0).getByTestId('public-text-error')).toHaveText('This text was decided already.');
    await expect(input(page, 0)).toHaveValue('My own words.');
    await expect(send(page, 0)).toBeEnabled();
    await expect(send(page, 0)).toBeFocused();
});

test('says why the text cannot be sent, on the button too, and counts as the server does', async ({ yak, page }) => {
    await yak.open(saved);

    await input(page, 0).fill('   ');
    await expect(send(page, 0)).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-problem')).toContainText('Write the text to send, or leave it out.');
    const reason = await checks(page).nth(0).getByTestId('public-text-problem').getAttribute('id');
    await expect(send(page, 0)).toHaveAttribute('aria-describedby', reason!);
    await expect(checks(page).nth(0).getByTestId('public-text-leave-out')).toBeEnabled();

    await input(page, 0).fill('x'.repeat(20005));
    await expect(send(page, 0)).toBeDisabled();
    await expect(checks(page).nth(0).getByTestId('public-text-problem')).toContainText('5 characters over the limit of 20,000');

    // 20,000 characters that take two UTF-16 units each, and spaces around 20,000 letters, are within the limit.
    await input(page, 0).fill('😀'.repeat(20000));
    await expect(send(page, 0)).toBeEnabled();
    await input(page, 0).fill(`  ${'x'.repeat(20000)}  `);
    await expect(send(page, 0)).toBeEnabled();
});

test('a newer text does not replace the one on screen: the person is told, Send waits, and the new text is one press away', async ({ yak, page }) => {
    await yak.open(saved);
    const read = revisionOf(yak, 'chk00001');
    await rewrite(yak, 'chk00001', 'Retry a list upload twice.');

    const changed = checks(page).nth(0).getByTestId('public-text-changed');
    await expect(changed).toContainText('Yak changed this text.');
    await expect(input(page, 0)).toHaveValue(brief);
    await expect(checks(page).nth(0).getByTestId('public-text-keep-mine')).toHaveCount(0);
    await expect(send(page, 0)).toBeDisabled();
    const reason = await checks(page).nth(0).getByTestId('public-text-problem').getAttribute('id');
    await expect(send(page, 0)).toHaveAttribute('aria-describedby', reason!);

    await checks(page).nth(0).getByTestId('public-text-show-new').click();

    await expect(changed).toHaveCount(0);
    await expect(input(page, 0)).toHaveValue('Retry a list upload twice.');
    await expect(send(page, 0)).toBeEnabled();
    yak.answer('POST', sendPath('chk00001'), () => undefined);
    await send(page, 0).click();
    expect((await yak.waitForSent('POST', sendPath('chk00001'))).body).toEqual({ text: 'Retry a list upload twice.', revision: read + 1 });
});

test('a newer text next to a draft: the draft stays, and Keep mine sends it with the new revision', async ({ yak, page }) => {
    await yak.open(saved);
    const read = revisionOf(yak, 'chk00001');
    await input(page, 0).fill('Typed by Jane.');
    await rewrite(yak, 'chk00001', 'Rewritten by the agent.');

    await expect(checks(page).nth(0).getByTestId('public-text-changed')).toContainText('Yak changed this text.');
    await expect(input(page, 0)).toHaveValue('Typed by Jane.');
    await expect(send(page, 0)).toBeDisabled();

    await checks(page).nth(0).getByTestId('public-text-keep-mine').click();

    await expect(checks(page).nth(0).getByTestId('public-text-changed')).toHaveCount(0);
    await expect(input(page, 0)).toHaveValue('Typed by Jane.');
    await expect(send(page, 0)).toBeEnabled();
    await send(page, 0).click();
    expect((await yak.waitForSent('POST', sendPath('chk00001'))).body).toEqual({ text: 'Typed by Jane.', revision: read + 1 });
});

test('a newer text with a draft can also be taken over: Show the new text drops the draft', async ({ yak, page }) => {
    await yak.open(saved);
    await input(page, 0).fill('Typed by Jane.');
    await rewrite(yak, 'chk00001', 'Rewritten by the agent.');

    await checks(page).nth(0).getByTestId('public-text-show-new').click();

    await expect(input(page, 0)).toHaveValue('Rewritten by the agent.');
});

test('shows the same line when the server refuses a press because the text changed, and keeps the draft', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', sendPath('chk00001'), () => {
        const check = cliRow(yak.props).publicTextChecks[0];
        check.text = 'Rewritten by the agent.';
        check.revision += 1;
        yak.props.errors = { stack: 'Yak changed this text. Read it again.' };
    });

    await input(page, 0).fill('Typed by Jane.');
    await send(page, 0).click();

    await expect(checks(page).nth(0).getByTestId('public-text-error')).toHaveText('Yak changed this text. Read it again.');
    await expect(checks(page).nth(0).getByTestId('public-text-changed')).toBeVisible();
    await expect(input(page, 0)).toHaveValue('Typed by Jane.');
    await expect(send(page, 0)).toBeDisabled();
});

test('takes over the new revision quietly when the newer text is the one in the box', async ({ yak, page }) => {
    await yak.open(saved);
    const read = revisionOf(yak, 'chk00001');
    await input(page, 0).fill('The same words.');

    await rewrite(yak, 'chk00001', 'The same words.');

    await expect(checks(page).nth(0)).toHaveAttribute('data-revision', String(read + 1));
    await expect(checks(page).nth(0).getByTestId('public-text-changed')).toHaveCount(0);
    await expect(send(page, 0)).toBeEnabled();
    await send(page, 0).click();
    expect((await yak.waitForSent('POST', sendPath('chk00001'))).body).toEqual({ text: 'The same words.', revision: read + 1 });
});

test('puts the focus on Show the new text when the server refuses a press because the text changed', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', sendPath('chk00001'), () => {
        const check = cliRow(yak.props).publicTextChecks[0];
        check.text = 'Rewritten by the agent.';
        check.revision += 1;
        yak.props.errors = { stack: 'Yak changed this text. Read it again.' };
    });

    await input(page, 0).fill('Typed by Jane.');
    await send(page, 0).click();

    await expect(checks(page).nth(0).getByTestId('public-text-show-new')).toBeFocused();
});

test('a row that works keeps its state, its Stop button and ring, and says that a text waits', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        const target = cliRow(props);
        target.publicTextChecks.shift();
        target.state = 'working';
        target.stateText = 'Running the tests';
        target.steps = [{ title: 'Add the flag', state: 'done' }, { title: 'Run the tests', state: 'active' }];
        target.actions.canStop = true;
    });

    await expect(row(page).getByTestId('board-stop')).toBeVisible();
    await expect(row(page).getByTestId('board-row-steps')).toContainText('Plan · 1 of 2 done');
    await expect(row(page).getByTestId('board-row-text-waits')).toHaveText('Text waits for you');
    await expect(row(page).getByTestId('board-row-toggle')).toContainText('Working, text waits for you');
});

test('a failed row is still announced as failed while a text waits', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        const target = cliRow(props);
        target.publicTextChecks.shift();
        target.state = 'failed';
        target.stateText = 'Failed';
    });

    await expect(row(page).getByTestId('board-row-toggle')).toContainText('Failed, text waits for you');
    await expect(row(page).getByTestId('board-row-text-waits')).toBeVisible();
});

test('keeps a draft when the row is closed and opened again', async ({ yak, page }) => {
    await yak.open(saved);
    await input(page, 1).fill('A draft that stays.');

    await row(page).getByTestId('board-row-toggle').click();
    await expect(row(page).getByTestId('board-row-content')).toBeHidden();
    await row(page).getByTestId('board-row-toggle').click();

    await expect(input(page, 1)).toHaveValue('A draft that stays.');
});

test('shows the reason of a text that waits again', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.board!.rows.find((candidate) => candidate.threadId === cli)!.publicTextChecks[1].reason = 'The sub-thread was busy. Send it again.';
    });

    await expect(checks(page).nth(1).getByTestId('public-text-reason')).toHaveText('The sub-thread was busy. Send it again.');
});

test('a message on a row that works shows on the closed row, and a new text opens the row once', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        const target = cliRow(props);
        target.publicTextChecks = [];
        target.state = 'working';
        target.stateText = 'Working';
    });
    await expect(row(page).getByTestId('board-row-content')).toBeHidden();
    await expect(row(page).getByTestId('board-row-text-waits')).toHaveCount(0);

    cliRow(yak.props).publicTextChecks.push({ id: 'chk00002', kind: 'message', text: 'Also keep the retry count in the settings file.', repo: 'acme/cli', reason: null, revision: 1 });
    cliRow(yak.props).state = 'needs_you';
    cliRow(yak.props).stateText = 'Waits for you';
    await announce(yak);

    await expect(row(page).getByTestId('board-row-content')).toBeVisible();
    await expect(row(page).getByRole('status')).toHaveText('A text for acme/cli waits for you.');

    await row(page).getByTestId('board-row-toggle').click();
    await expect(row(page).getByTestId('board-row-content')).toBeHidden();
    await expect(row(page).getByTestId('board-row-text-waits')).toHaveText('Text waits for you');
    await expect(row(page).getByTestId('board-row-toggle')).toContainText('Text waits for you');

    // The same text again does not open the row the person closed; a new one does.
    await announce(yak);
    await expect(row(page).getByTestId('board-row-content')).toBeHidden();
    cliRow(yak.props).publicTextChecks.push({ id: 'chk00003', kind: 'message', text: 'A second note.', repo: 'acme/cli', reason: null, revision: 1 });
    await announce(yak);
    await expect(row(page).getByTestId('board-row-content')).toBeVisible();
});

test('shows the text without buttons to a viewer who cannot decide, and says who does', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.canDrive = false;
        props.board!.rows.find((candidate) => candidate.threadId === cli)!.publicTextDecider = 'Jane Cooper';
    });

    await expect(checks(page).nth(0).getByTestId('public-text-readonly')).toHaveText(brief);
    await expect(checks(page).nth(0)).toContainText('This brief waits for Jane Cooper');
    await expect(checks(page).nth(0)).toContainText('Jane Cooper checks it for private details before Yak starts.');
    await expect(checks(page).nth(1).getByTestId('public-text-decider')).toHaveText('Jane Cooper decides whether this is sent.');
    await expect(row(page).getByTestId('public-text-send')).toHaveCount(0);
    await expect(row(page).getByTestId('public-text-leave-out')).toHaveCount(0);
    await expect(row(page).getByTestId('public-text-input')).toHaveCount(0);
});

test('says on the row that sent text has not arrived yet, next to the line of the work', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        const target = cliRow(props);
        target.publicTextChecks = [];
        target.state = 'working';
        target.stateText = 'Working';
        target.publicTextIsSentAndWaits = true;
    });

    await expect(row(page).getByTestId('board-row-line')).not.toHaveText(/Sent, waits/);
    await expect(row(page).getByTestId('board-row-line')).toBeVisible();
    await expect(row(page).getByTestId('board-row-sent-waits')).toHaveText('Sent, waits until the sub-thread can take it');
});

test('keeps the error text readable on the blue surface in light and dark', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        cliRow(props).publicTextChecks[0].reason = 'The sub-thread was busy. Send it again.';
    });
    yak.answer('POST', sendPath('chk00001'), () => {
        yak.props.errors = { stack: 'This text was decided already.' };
    });
    await send(page, 0).click();
    await expect(checks(page).nth(0).getByTestId('public-text-error')).toBeVisible();

    for (const scheme of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme: scheme });
        await page.evaluate(axe);
        const faults = await checks(page).nth(0).evaluate(async (section) => {
            const { violations } = await (window as unknown as { axe: { run: (root: Element, options: object) => Promise<{ violations: { id: string; nodes: { html: string }[] }[] }> } }).axe.run(section, { runOnly: ['color-contrast'] });

            return violations.map(({ id, nodes }) => `${id}: ${nodes.map(({ html }) => html.slice(0, 80)).join(' | ')}`);
        });
        expect(faults, scheme).toEqual([]);
    }
});

test('fits at phone width without a sideways scroll and keeps the buttons in reach', async ({ yak, page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await yak.open(saved);

    await expect(checks(page).nth(0)).toBeVisible();
    await send(page, 0).scrollIntoViewIfNeeded();
    await expect(send(page, 0)).toBeInViewport();
    expect((await send(page, 0).boundingBox())!.height).toBeGreaterThanOrEqual(40);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    const box = await checks(page).nth(0).boundingBox();
    expect(box!.x + box!.width).toBeLessThanOrEqual(390);
});
