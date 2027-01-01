import type { Page } from 'playwright/test';
import { expect, savedPage, test, type Yak } from '../support/yak.ts';

test.describe('the automation that a setup run proposed', () => {
    test('shows each field with its reason, and what it read under a fold', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = page.getByTestId('thread-automation-card');

        await expect(card).toContainText('Trim CI run-time');
        await expect(card.getByTestId('draft-row-when')).toContainText('CI config changes a few times a week, so daily is enough.');
        await expect(card.getByTestId('draft-row-in')).toContainText('acme/app');
        await expect(card.getByTestId('draft-row-in')).toContainText('The other repository has a 3 minute CI');
        await expect(card.getByTestId('draft-row-steps')).toContainText('Ci timing');
        await expect(card.getByTestId('draft-row-steps')).toContainText('Skips the run when nothing got slower');
        await expect(card.getByTestId('draft-row-limits')).toContainText('Starts at most 1 thread a run');
        await expect(card.getByTestId('draft-row-limits')).toContainText('One idea at a time');
        await expect(card.getByTestId('draft-row-memory')).toContainText('Median of the last 30 runs on main: 14m 20s');

        await expect(card.getByText('.github/workflows/ci.yml')).toHaveCount(0);
        await card.getByRole('button', { name: /What it read \(2\)/ }).click();
        await expect(card.getByText('.github/workflows/ci.yml')).toBeVisible();
        await expect(card.getByText('github.com/acme/app/actions')).toBeVisible();
    });

    test('marks what asks for more than the plain defaults', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const asks = page.getByTestId('thread-automation-card').getByTestId('draft-ask');

        await expect(asks).toHaveCount(1);
        await expect(asks).toContainText('Rerun ci job');
        await expect(asks).toContainText('Team tools, needs your yes');
        await expect(asks).toContainText('Needed to measure a change twice.');
    });

    test('asks for write tools with unticked boxes, and sends only what the person ticks', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/proposal/turn-on`, () => {
            card.isActive = true;
        });
        const wanted = page.getByTestId('draft-wanted-writes');
        const box = wanted.getByRole('checkbox', { name: /Rerun job in GitHub/ });

        await expect(wanted).toContainText('Re-runs a failed job to measure a change twice.');
        await expect(box).not.toBeChecked();
        await expect(page.getByTestId('write-picker')).toHaveCount(0);

        await box.click();
        await page.getByTestId('thread-automation-who').getByRole('button', { name: 'Team' }).click();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/proposal/turn-on`)).body).toEqual({ revision: card.revision, allowedWrites: ['github.rerun_job'], isPrivate: false, timezone: 'UTC' });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Trim CI run-time is on.');
    });

    test('turns on with nothing allowed when nothing is ticked', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const card = yak.props.automationCard;

        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/proposal/turn-on`)).body).toMatchObject({ allowedWrites: [], isPrivate: card.isPrivate });
    });

    test('Dismiss takes the card away', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2');
        const { id, revision } = yak.props.automationCard!;
        let release = () => {};
        const held = new Promise<void>((resolve) => { release = resolve; });
        yak.answer('DELETE', `/automations/${id}/proposal`, async () => {
            await held;
            yak.props.automationCard = null;
        });
        await page.getByTestId('thread-automation-dismiss').click();

        await expect(page.getByTestId('thread-automation-turn-on')).toBeDisabled();
        await expect(page.getByTestId('thread-automation-ask')).toBeDisabled();
        release();
        await expect(page.getByTestId('thread-automation-card')).toHaveCount(0);
        expect((await yak.waitForSent('DELETE', `/automations/${id}/proposal`)).body).toEqual({ revision });
    });

    test('shows an old draft as it always did, and turns it on the old way', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/toggle`, () => {
            card.isActive = true;
        });

        await expect(page.getByTestId('thread-automation-card')).toContainText('Not on yet');
        await expect(page.getByTestId('draft-evidence')).toHaveCount(0);
        await expect(page.getByTestId('draft-wanted-writes')).toHaveCount(0);
        await page.getByTestId('thread-automation-who').getByRole('button', { name: 'Team' }).click();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/toggle`)).body).toMatchObject({ on: true, revision: card.revision, isPrivate: false, timezone: 'UTC' });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Weekly report is on.');
        await expect(page.getByTestId('thread-automation-card')).toHaveCount(0);
    });
});

test.describe('the proposed automation in a long thread', () => {
    const card = (page: Page) => page.getByTestId('thread-automation-card');
    const line = (page: Page) => page.getByTestId('answer-line');
    const scroller = (page: Page) => page.getByTestId('thread-conversation-scroller');

    const openLong = (yak: Yak, change: (automation: NonNullable<Yak['props']['automationCard']>) => void = () => {}) =>
        yak.open('thread/conversation/long', (props) => {
            const { automationCard } = savedPage('thread/automation-proposed-v2').props;
            change(automationCard);
            Object.assign(props, { automationCard });
        });

    const scrollUp = async (page: Page) => {
        await scroller(page).hover({ position: { x: 100, y: 60 } });
        await page.mouse.wheel(0, -2500);
        await expect(card(page)).not.toBeInViewport();
    };

    /** Clicks the line once it has moved into place: a click that retries on a moving button scrolls the thread itself. */
    const followLine = async (page: Page) => {
        await expect(line(page)).not.toHaveAttribute('inert', /.*/);
        await line(page).evaluate((element) => Promise.all(element.getAnimations().map((animation) => animation.finished)));
        await page.getByTestId('answer-line-go').click();
    };

    for (const [name, viewport] of [['a wide window', { width: 1280, height: 860 }], ['a phone', { width: 390, height: 844 }]] as const) {
        test(`scrolls with the thread in ${name}, and one line leads back to it`, async ({ yak, page }) => {
            await page.setViewportSize(viewport);
            await openLong(yak);
            await expect(page.getByTestId('thread-automation-turn-on')).toBeInViewport({ ratio: 0.99 });
            await expect(line(page)).toHaveAttribute('inert', '');

            await scrollUp(page);
            await expect(line(page)).toContainText('Automation ready to check · Trim CI run-time');
            await followLine(page);

            await expect(card(page).getByRole('heading', { name: 'Trim CI run-time' })).toBeInViewport({ ratio: 0.99 });
            await expect(card(page)).toBeFocused();
            await expect(line(page)).toHaveAttribute('inert', '');
        });
    }

    test('keeps the reason on the card when it is not turned on, and the line says so', async ({ yak, page }) => {
        await openLong(yak);
        const { id } = yak.props.automationCard!;
        yak.answer('POST', `/automations/${id}/proposal/turn-on`, () => {
            yak.props.errors = { revision: 'This draft changed. Look at it again.' };
        });
        await page.getByTestId('thread-automation-turn-on').click();

        await expect(page.getByTestId('thread-automation-error')).toHaveText('This draft changed. Look at it again.');
        await expect(page.getByTestId('thread-automation-turn-on')).toBeEnabled();
        await scrollUp(page);
        await expect(line(page)).toContainText('The automation was not turned on · Trim CI run-time');
    });

    test('says that the server failed', async ({ yak, page }) => {
        await openLong(yak);
        yak.answer('POST', `/automations/${yak.props.automationCard!.id}/proposal/turn-on`, { status: 500, body: 'error' });
        await page.getByTestId('thread-automation-turn-on').click();

        await expect(page.getByTestId('thread-automation-error')).toHaveText('Yak could not turn it on. Try again.');
    });

    test('keeps the card when it is not dismissed, and the line does not speak of turning on', async ({ yak, page }) => {
        await openLong(yak);
        yak.answer('DELETE', `/automations/${yak.props.automationCard!.id}/proposal`, { status: 500, body: 'error' });
        await page.getByTestId('thread-automation-dismiss').click();

        await expect(page.getByTestId('thread-automation-error')).toHaveText('Yak could not dismiss it. Try again.');
        await expect(page.getByTestId('thread-automation-dismiss')).toBeEnabled();
        await scrollUp(page);
        await expect(line(page)).toContainText('Automation ready to check · Trim CI run-time');
    });

    /** Yak draws the draft again, and the open page reloads. */
    const redraw = async (yak: Yak, page: Page, change: (automation: NonNullable<Yak['props']['automationCard']>) => void) => {
        Object.assign(yak.props.automationCard!, { revision: 'redrawn', name: 'Trim CI again' });
        change(yak.props.automationCard!);
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'redrawn' });
        await expect(card(page).getByRole('heading', { name: 'Trim CI again' })).toBeVisible();
    };

    test('keeps the reason that came with a new draft, and drops it when Yak draws the draft again', async ({ yak, page }) => {
        await openLong(yak);
        yak.answer('POST', `/automations/${yak.props.automationCard!.id}/proposal/turn-on`, () => {
            yak.props.automationCard!.revision = 'changed-meanwhile';
            yak.props.errors = { revision: 'This draft changed. Look at it again.' };
        });
        await page.getByTestId('thread-automation-turn-on').click();
        await expect(page.getByTestId('thread-automation-error')).toHaveText('This draft changed. Look at it again.');
        await expect(line(page)).toContainText('The automation was not turned on');

        yak.props.errors = {};
        await redraw(yak, page, () => {});

        await expect(page.getByTestId('thread-automation-error')).toHaveCount(0);
        await expect(line(page)).toContainText('Automation ready to check · Trim CI again');
    });

    test('drops the reason when Yak draws only the steps again, and keeps it while the draft stays the same', async ({ yak, page }) => {
        await openLong(yak);
        yak.answer('POST', `/automations/${yak.props.automationCard!.id}/proposal/turn-on`, () => {
            yak.props.errors = { automation: 'Connect your Claude account first.' };
        });
        await page.getByTestId('thread-automation-turn-on').click();
        await expect(page.getByTestId('thread-automation-error')).toHaveText('Connect your Claude account first.');

        yak.props.errors = {};
        yak.props.automationCard!.tellsOthers = ['Priya'];
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'same-draft' });
        await expect(card(page)).toContainText('You and Priya');
        await expect(page.getByTestId('thread-automation-error')).toBeVisible();

        // The revision leaves the proposal out, so it stays the same here.
        yak.props.automationCard!.proposal!.steps = { value: [{ step: 'read_the_logs', settings: {}, reason: null }], reason: null };
        yak.append('thread', { status: 'open', sandboxState: 'none', runnerState: 'idle', blockedReason: null, showKey: 'other-steps' });
        await expect(card(page)).toContainText('Read the logs');
        await expect(page.getByTestId('thread-automation-error')).toHaveCount(0);
    });

    test('allows only the write tools that the card still shows after Yak draws it again', async ({ yak, page }) => {
        await openLong(yak);
        await page.getByTestId('draft-wanted-writes').getByRole('checkbox', { name: /Rerun job in GitHub/ }).click();
        await redraw(yak, page, (automation) => {
            delete automation.proposal!.write_tools_wanted;
        });
        await expect(page.getByTestId('draft-wanted-writes')).toHaveCount(0);

        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${yak.props.automationCard!.id}/proposal/turn-on`)).body).toMatchObject({ revision: 'redrawn', allowedWrites: [] });
    });

    test('Ask for changes goes to the message field and keeps what is typed there', async ({ yak, page }) => {
        await openLong(yak);
        const field = page.getByTestId('thread-composer-input');
        await field.fill('Run it on Mondays');
        await page.getByTestId('thread-automation-ask').click();

        await expect(field).toBeFocused();
        await expect(field).toHaveValue('Run it on Mondays');
        await expect(card(page).getByRole('link', { name: 'Change it first' })).toHaveCount(0);
    });

    test('a paused automation has a page, so its link stays', async ({ yak, page }) => {
        await openLong(yak, (automation) => Object.assign(automation, { isDraft: false }));

        await expect(card(page).getByRole('link', { name: 'Change it first' })).toBeVisible();
        await expect(page.getByTestId('thread-automation-ask')).toHaveCount(0);
        await expect(page.getByTestId('thread-automation-dismiss')).toHaveCount(0);
    });

    test('a paused automation shows its rules of now, and turns on again with the write tools it had', async ({ yak, page }) => {
        await openLong(yak, (automation) => Object.assign(automation, {
            isDraft: false,
            proposal: null,
            currentRules: { steps: { value: [{ step: 'read_the_logs', reason: null }], reason: null }, guardrails: { value: { runs_per_day: 2 }, reason: null } },
            writeTools: [
                { name: 'github.rerun_job', label: 'Rerun job', connection: 'GitHub', isAllowed: true },
                { name: 'github.add_label', label: 'Add label', connection: 'GitHub', isAllowed: false },
            ],
        }));
        const { id, revision } = yak.props.automationCard!;

        await expect(card(page).getByTestId('draft-row-steps')).toContainText('Read the logs');
        await expect(card(page).getByTestId('draft-row-limits')).toContainText('Runs at most 2 times a day');
        await expect(page.getByTestId('write-picker')).toBeVisible();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${id}/toggle`)).body).toEqual({ on: true, revision, allowedWrites: ['github.rerun_job'], timezone: 'UTC' });
        expect(yak.sentTo('POST', `/automations/${id}/proposal/turn-on`)).toHaveLength(0);
    });

    test('a call automation turns on here, and its address stays when the page reloads its parts', async ({ yak, page }) => {
        await openLong(yak, (automation) => Object.assign(automation, { trigger: 'call', triggerText: 'When it is called' }));
        const callUrl = 'https://yak.test/webhooks/automations/secret';
        yak.answer('POST', `/automations/${yak.props.automationCard!.id}/proposal/turn-on`, () => {
            yak.props.automationCard!.isActive = true;
            yak.props.flash = { ...yak.props.flash, callUrl };
        });
        await page.getByTestId('thread-automation-turn-on').click();

        await expect(page.getByTestId('thread-automation-on')).toBeVisible();
        await expect(page.getByTestId('automation-call-address')).toContainText(callUrl);
        await expect(page.getByTestId('automation-call-address')).toBeInViewport({ ratio: 0.99 });
        await expect(line(page)).toHaveCount(0);
    });

    test('a call automation cannot be turned on in the Mac app', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed-v2', (props) => {
            props.isDesktopSession = true;
            Object.assign(props.automationCard!, { trigger: 'call' });
        });

        await expect(page.getByTestId('desktop-notice')).toBeVisible();
        await expect(page.getByTestId('thread-automation-turn-on')).toHaveCount(0);
    });

    test('a pinned question keeps its place, and the automation scrolls behind it', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1440, height: 1000 });
        const { question, card: kind, composer } = savedPage('thread/questions/live').props;
        await yak.open('thread/conversation/long', (props) => Object.assign(props, { question, card: kind, composer, automationCard: savedPage('thread/automation-proposed-v2').props.automationCard }));

        await expect(page.getByTestId('thread-questions')).toHaveAttribute('data-pinned', 'true');
        await expect(page.getByTestId('thread-automation-turn-on')).toBeInViewport({ ratio: 0.99 });
        await scrollUp(page);
        await expect(page.getByTestId('questions-next')).toBeInViewport({ ratio: 0.99 });
    });
});
