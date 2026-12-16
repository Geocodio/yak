import { expect, test } from '../support/yak.ts';

const saved = 'thread/families/public-brief-review';
const sendPath = '/threads/thread01/public-text/chk00001/send';
const leavePath = '/threads/thread01/public-text/chk00001/leave-out';
const brief = 'Retry a list upload up to three times when the API answers with status 503. Wait one second longer before each try.';

test('says Needs review, puts Review in the progress row, and keeps the conversation for the brief card', async ({ yak, page }) => {
    await yak.open(saved);

    await expect(page.getByTestId('thread-status-pill')).toHaveText('Needs review');
    const steps = page.getByTestId('thread-progress-row').getByRole('listitem');
    await expect(steps.nth(0)).toContainText('Received');
    await expect(steps.nth(1)).toContainText('Review');
    await expect(steps.nth(1)).toHaveAttribute('aria-current', 'step');
    await expect(steps.nth(2)).toContainText('Picked up');
    await expect(page.getByTestId('child-brief')).toHaveCount(0);

    const card = page.getByTestId('public-text-check');
    await expect(card).toContainText('Check this brief before Yak starts');
    await expect(card).toContainText('Yak wrote this brief from a private thread, and acme/cli is public. What you send can show up in a public pull request, so take out anything private first.');
    await expect(card.getByTestId('public-text-waiting-since')).toContainText('Waiting since');
    await expect(card.getByTestId('public-text-input')).toHaveValue(brief);
    await expect(card.getByTestId('public-text-send')).toHaveText('Send and start');
    await expect(card.getByTestId('public-text-leave-out')).toHaveText("Don't send");
    await expect(card).toContainText('Yak skips this sub-thread.');
});

test('turns the composer off until the brief is sent', async ({ yak, page }) => {
    await yak.open(saved);

    await expect(page.getByTestId('thread-composer-input')).toBeDisabled();
    await expect(page.getByTestId('thread-composer-input')).toHaveAttribute('placeholder', 'Send the brief first');
});

test('sends the brief from the sub-thread page to the main thread, with the revision that was read', async ({ yak, page }) => {
    await yak.open(saved);
    const read = yak.props.publicReview!.checks[0].revision;
    yak.answer('POST', sendPath, () => {
        yak.props.publicReview = null;
    });

    await page.getByTestId('public-text-input').fill('  Retry a list upload three times on status 503.  ');
    await page.getByTestId('public-text-send').click();

    expect((await yak.waitForSent('POST', sendPath)).body).toEqual({ text: 'Retry a list upload three times on status 503.', revision: read });
    await expect(page.getByTestId('public-text-check')).toHaveCount(0);
    // The card is gone, so the page says what happened.
    await expect(page.getByTestId('public-review-announcement')).toHaveText('Sent.');
});

test('leaves the brief out with Do not send', async ({ yak, page }) => {
    await yak.open(saved);
    yak.answer('POST', leavePath, () => {
        yak.props.publicReview = null;
    });

    await page.getByTestId('public-text-leave-out').click();

    await yak.waitForSent('POST', leavePath);
    await expect(page.getByTestId('public-text-check')).toHaveCount(0);
    await expect(page.getByTestId('public-review-announcement')).toHaveText('Left out.');
});

test('shows the brief and a link to the main thread to somebody who cannot send it, and names who decides', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.publicReview!.canDrive = false;
        props.publicReview!.decider = 'Jane Cooper';
    });

    const card = page.getByTestId('public-text-check');
    await expect(card).toContainText('This brief waits for Jane Cooper');
    await expect(card).toContainText('Jane Cooper checks it for private details before Yak starts.');
    await expect(card.getByTestId('public-text-readonly')).toHaveText(brief);
    await expect(card.getByTestId('public-text-decider')).toHaveCount(0);
    await expect(card.getByTestId('public-text-send')).toHaveCount(0);
    await expect(card.getByRole('link', { name: 'Open the parent thread' })).toHaveAttribute('href', '/threads/thread01');
});

test('names a person when nobody is known', async ({ yak, page }) => {
    await yak.open(saved, (props) => {
        props.publicReview!.canDrive = false;
        props.publicReview!.decider = null;
    });

    await expect(page.getByTestId('public-text-check')).toContainText('This brief waits for a person');
});
