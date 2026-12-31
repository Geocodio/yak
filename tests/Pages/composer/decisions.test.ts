import { runInApp } from '../embed/helpers.ts';
import { expect, test, type Yak } from '../support/yak.ts';
import { answerNoteStore, serveFrames } from '../files/helpers.ts';
import { savedEvents } from './helpers.ts';

const decisions = '/threads/thread01/decisions';
const board = '<!doctype html><title>Board</title><p>Deal board</p>';

/** What a shared file's frame loads. */
function serveFiles(yak: Yak): void {
    yak.answer('GET', /\/files\/[^/]+\/raw$/, { body: board, contentType: 'text/html' });
}

test.describe('the decision card', () => {
    test('shows both requests and the choices, and sends the choice that is clicked', async ({ yak, page }) => {
        await yak.open('thread/decisions/open');
        yak.answer('POST', `${decisions}/1/choice`, { status: 409, json: { message: 'Someone answered this decision already.' } });
        const card = page.getByTestId('decision-card');

        await expect(card).toContainText("Jane's request would undo Priya's");
        await expect(page.getByTestId('decision-ask-first')).toContainText('Priya');
        await expect(page.getByTestId('decision-ask-second')).toContainText('Group the board by owner');
        await expect(page.getByTestId('decision-ask-second')).toContainText('Waiting.');
        await expect(page.getByTestId('decision-reason')).toContainText('Both change how the board is grouped.');
        await expect(page.getByTestId('decision-raised-by')).toContainText('Raised by Sam');
        await expect(page.getByTestId('decision-choice-second')).toContainText("Jane's first");
        await expect(page.getByTestId('decision-choice-first')).toContainText("Priya's first");
        await expect(page.getByTestId('decision-choice-both')).toHaveCount(0);
        await expect(page.getByTestId('decision-code-line')).toContainText('For code changes, pick whose request goes first.');
        await expect(page.getByTestId('decision-foot')).toContainText('Open until someone decides');

        await page.getByTestId('decision-choice-second').click();

        expect((await yak.waitForSent('POST', `${decisions}/1/choice`)).body).toEqual({ choice: 'second' });
        // The refusal of a card that is out of date shows in the card, and the buttons come back.
        await expect(page.getByTestId('decision-error')).toContainText('Someone answered this decision already.');
        await expect(page.getByTestId('decision-choice-second')).toBeEnabled();
    });

    test('shows who decided, and no more choices, once it is answered', async ({ yak, page }) => {
        await yak.open('thread/decisions/decided');

        await expect(page.getByTestId('decision-foot')).toContainText("Sam chose Jane's first");
        await expect(page.getByTestId('decision-choice-second')).toHaveCount(0);
        await expect(page.getByTestId('decision-code-line')).toHaveCount(0);
    });

    test('offers Build both for a shared file', async ({ yak, page }) => {
        await yak.open('thread/decisions/shared-file');

        await expect(page.getByTestId('decision-choice-both')).toContainText('Build both');
        await expect(page.getByTestId('decision-ask-first')).toContainText('Done');
        await expect(page.getByTestId('decision-raised-by')).toContainText('Yak raised this');
        await expect(page.getByTestId('decision-choice-second')).toBeVisible();

        await page.getByTestId('decision-choice-both').click();

        expect((await yak.waitForSent('POST', `${decisions}/1/choice`)).body).toEqual({ choice: 'both' });
    });
});

test.describe('raising a decision by hand', () => {
    test('opens the form from the queue, sends the reason and shows a refusal', async ({ yak, page }) => {
        await yak.open('thread/decisions/held');
        await expect(page.getByTestId('decision-card')).toHaveCount(0);
        yak.answer('POST', decisions, { status: 422, json: { message: 'There is no request from someone else to weigh this against.' } });

        await page.getByTestId('queued-message-raise-1').click();
        await expect(page.getByTestId('raise-decision-form')).toContainText("Why can't both be done?");
        await page.getByTestId('raise-decision-reason').fill('Owner columns replace the stage columns.');
        await page.getByTestId('raise-decision-submit').click();

        expect((await yak.waitForSent('POST', decisions)).body).toEqual({ request_id: 1, reason: 'Owner columns replace the stage columns.' });
        await expect(page.getByTestId('raise-decision-error')).toContainText('There is no request from someone else to weigh this against.');
        await expect(page.getByTestId('raise-decision-form')).toBeVisible();
        await expect(page.getByTestId('decision-card')).toHaveCount(0);
    });

    test('pauses the queue while the decision is open and takes the raise action away', async ({ yak, page }) => {
        await yak.open('thread/decisions/open');

        await expect(page.getByTestId('thread-queue-paused')).toContainText('Paused: waiting for a decision');
        await expect(page.getByTestId('thread-queue-resume')).toHaveCount(0);
        await expect(page.locator('[data-testid^="queued-message-raise-"]')).toHaveCount(0);
    });

    test('offers no raise action to a person who is alone in the thread', async ({ yak, page }) => {
        await yak.open('thread/queue/waiting');

        await expect(page.getByTestId('thread-queued-messages')).toBeVisible();
        await expect(page.locator('[data-testid^="queued-message-raise-"]')).toHaveCount(0);
        await expect(page.getByTestId('decision-card')).toHaveCount(0);
    });
});

test.describe('the variants of a shared file', () => {
    const openPreview = async (page: import('playwright/test').Page, fileName = 'board.html') => {
        await page.getByTestId('thread-dock-toggle-preview').click();
        await page.getByTestId('preview-target-picker').click();
        await page.locator('[data-testid^="preview-target-file:"]', { hasText: fileName }).click();
    };

    test.use({ viewport: { width: 1400, height: 900 } });

    test('shows one variant at a time with who asked for each, and keeps the other loaded', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/variants');
        await openPreview(page);

        await expect(page.getByTestId('variants-view')).toContainText('2 variants of board.html');
        await expect(page.getByTestId('variants-pane-a')).toContainText('asked by Priya');
        await expect(page.getByTestId('variants-pane-b')).toContainText('asked by Jane');
        await expect(page.getByTestId('variants-segment-a')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('variants-pane-b')).toBeHidden();
        await expect(page.getByTestId('shared-file-view')).toHaveCount(0);
        await expect(page.locator('[data-testid="variants-view"] [data-testid="output-frame"]')).toHaveCount(2);

        await page.getByTestId('variants-segment-b').click();

        await expect(page.getByTestId('variants-pane-b')).toBeVisible();
        await expect(page.getByTestId('variants-pane-a')).toBeHidden();
        await expect(page.locator('[data-testid="variants-view"] [data-testid="output-frame"]')).toHaveCount(2);
    });

    test('pins a note made in the second variant to the file of that variant', async ({ yak, page }) => {
        serveFrames(yak);
        answerNoteStore(yak);
        await yak.open('thread/decisions/variants');
        yak.answers['/threads/thread01/notes'] = { notes: [], waitingSendKeys: [] };
        await openPreview(page);
        const paneB = page.getByTestId('variants-pane-b');

        await page.getByTestId('variants-segment-b').click();
        await page.getByTestId('note-mode-toggle').click();
        await paneB.frameLocator('[data-testid="output-frame"]').locator('.cards article:nth-of-type(2) h3').click();
        await page.getByTestId('note-editor-body').fill('Make the owner column wider.');
        await page.getByTestId('note-editor-save').click();

        const sent = await yak.waitForSent('POST', '/threads/thread01/notes');
        const variantB = await paneB.getByTestId('output-frame').getAttribute('src');
        expect(variantB).toContain(String((sent.body.anchor as { artifactId: string }).artifactId));
        await expect(paneB.getByTestId('note-pin')).toBeVisible();
        await expect(page.getByTestId('variants-pane-a').getByTestId('note-pin')).toHaveCount(0);
    });

    test('shows a preference as a name and moves it with the person', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/variants');
        await openPreview(page);
        const me = { id: 4, name: 'Sam Lee', firstName: 'Sam', initials: 'SL', avatarUrl: null, colour: 3 };

        yak.answer('PUT', `${decisions}/1/preference`, (sent) => {
            const events = yak.answers['/threads/thread01/events'];
            events.latestSequence += 1;
            events.events.push({ sequence: events.latestSequence, type: 'decision', data: { ...events.events.filter((event: { type: string }) => event.type === 'decision').at(-1).data, preferences: sent.body.variant === null ? [] : [{ person: me, variant: sent.body.variant }] }, createdAt: '2026-03-02T09:31:00+00:00' });
            yak.live.send('private-thread.thread01', 'thread.event', events.events.at(-1));

            return { json: { decision: events.events.at(-1).data } };
        });
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        await page.getByTestId('variants-segment-b').click();
        await page.getByTestId('variants-prefer-b').click();
        expect((await yak.waitForSent('PUT', `${decisions}/1/preference`)).body).toEqual({ variant: 'b' });
        await expect(page.getByTestId('variants-prefer-b')).toHaveAttribute('aria-pressed', 'true');
        await expect(page.getByTestId('variants-pane-prefs-b')).toContainText('Sam');
        await expect(page.getByTestId('variants-row-b')).toContainText('Sam prefers B');

        await page.getByTestId('variants-segment-a').click();
        await page.getByTestId('variants-prefer-a').click();
        await expect(page.getByTestId('variants-pane-prefs-a')).toContainText('Sam');
        await expect(page.getByTestId('variants-pane-prefs-b')).not.toContainText('Sam');
        await expect(page.getByTestId('variants-row-a')).toContainText('Sam prefers A');
        await expect(page.getByTestId('variants-row-b')).not.toContainText('Sam prefers');
        await expect(page.getByTestId('variants-prefer-b')).toHaveAttribute('aria-pressed', 'false');
    });

    test('says Yak is building a missing variant while the turn runs', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/building');
        await openPreview(page);

        await expect(page.getByTestId('variants-building-b')).toContainText('Yak is building this for Jane');
        await expect(page.getByTestId('variants-building-a')).toContainText('Yak is building this for Priya');
        await expect(page.getByTestId('variants-pick-b')).toBeDisabled();
    });

    test('says that a variant was not built once the turn ended without it', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/built-one');
        await openPreview(page);

        await expect(page.getByTestId('variants-building-b')).toContainText('Yak did not build this variant.');
        await expect(page.getByTestId('variants-pick-b')).toBeDisabled();
        await expect(page.getByTestId('variants-building-a')).toHaveCount(0);
    });

    test('sends the pick of a variant', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/variants');
        await openPreview(page);

        await page.getByTestId('variants-pick-b').click();

        expect((await yak.waitForSent('POST', `${decisions}/1/pick`)).body).toEqual({ pick: 'b' });
    });

    test('shows the file again in Preview after the pick, and its outcome line opens the other variant', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/picked');
        const outcome = page.getByTestId('decision-outcome');

        await expect(page.getByTestId('message-after-decision')).toContainText('After the decision');
        await expect(outcome).toContainText("Sam picked B. Variant A stays in the file's history.");
        await expect(page.getByText('Use variant B for board.html')).toHaveCount(0);

        await page.getByTestId('decision-outcome-view').click();

        await expect(page.locator('[data-testid="shared-file-view"][data-file-id]')).toBeVisible();
        await expect(page.getByTestId('variants-view')).toHaveCount(0);
    });

    test('offers Show the variants on the catch-up card, and opens both', async ({ yak, page }) => {
        serveFiles(yak);
        await yak.open('thread/decisions/recap');

        await page.getByTestId('thread-recap-show-variants').click();

        await expect(page.getByTestId('compare-window').getByTestId('variants-pane-a')).toBeVisible();
        await expect(page.getByTestId('compare-window').getByTestId('variants-pane-b')).toBeVisible();
    });
});

test.describe('in the phone app', () => {
    test.use({ viewport: { width: 390, height: 844 } });
    test.beforeEach(async ({ page }) => runInApp(page));

    test('shows the decision card without buttons to answer it', async ({ yak, page }) => {
        await yak.open('thread/embed/conversation');
        const [raised] = savedEvents('decisions/open', 'decision').slice(-1);
        yak.append('decision', raised.data);

        await expect(page.getByTestId('decision-card')).toContainText("Jane's request would undo Priya's");
        await expect(page.getByTestId('decision-foot')).toContainText('Open until someone decides');
        await expect(page.getByTestId('decision-choice-second')).toHaveCount(0);
        await expect(page.getByTestId('decision-choice-first')).toHaveCount(0);
    });
});
