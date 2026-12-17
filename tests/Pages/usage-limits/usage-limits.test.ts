import { expect, test } from '../support/yak.ts';

const page_ = 'usage-limits/index';

test.describe('the usage limits of the accounts a person can see', () => {
    test('shows each account with its meters, shared accounts first', async ({ yak, page }) => {
        await yak.open(page_);
        const cards = page.getByTestId('usage-card');

        await expect(cards).toHaveCount(3);
        await expect(cards.first()).toHaveAttribute('data-account', 'Yak');
        await expect(cards.first()).toContainText('Shared');
        await expect(cards.first().getByTestId('meter-five_hour')).toContainText('93%');
        await expect(cards.first().getByTestId('meter-five_hour')).toContainText('Resets in 50 min, at 10:20');
        await expect(cards.first().getByTestId('usage-chip')).toHaveText('Near limit');
        await expect(cards.first().getByTestId('pace-warning')).toContainText('At this pace it runs out around');
        await expect(page.getByTestId('live-status')).toHaveText('Live, updated 09:30');
    });

    test('links to the Claude account settings from the header', async ({ yak, page }) => {
        await yak.open(page_);

        await expect(page.getByTestId('manage-accounts')).toHaveAttribute('href', '/settings/claude-accounts');
    });

    test('gives a plan with a weekly limit only just the weekly meter and a note', async ({ yak, page }) => {
        await yak.open(page_);
        const card = page.getByTestId('usage-card').filter({ hasText: 'Personal' });

        await expect(card.getByTestId('meter-seven_day')).toBeVisible();
        await expect(card.getByTestId('meter-five_hour')).toHaveCount(0);
        await expect(card).toContainText('This plan has a weekly limit only, no 5-hour limit.');
        await expect(card).toContainText('Last read 14 h 30 min ago, no tasks since');
    });

    test('fills the bar at 100% and says how many threads wait on a shared account', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            const five = props.accounts[0].current.fiveHour;
            five.percent = 100;
            five.status = 'rejected';
        });
        const card = page.getByTestId('usage-card').first();

        await expect(card.getByTestId('usage-chip')).toHaveText('Limit reached');
        await expect(card.getByTestId('limit-callout')).toContainText('Work on this account waits for the reset. 3 threads are waiting now.');
        await expect(card.getByTestId('limit-callout').getByRole('link', { name: 'See waiting threads' })).toHaveAttribute('href', '/threads/log');
        const fill = card.getByTestId('meter-five_hour').getByRole('img').locator('div');
        expect((await fill.evaluate((element) => element.getBoundingClientRect().width)) / (await fill.evaluate((element) => element.parentElement?.getBoundingClientRect().width ?? 1))).toBeCloseTo(1, 2);
    });

    test('shows the Fable limit beside the 5-hour and weekly limits', async ({ yak, page }) => {
        await yak.open(page_);
        const card = page.getByTestId('usage-card').first();

        await expect(card.getByTestId('meter-fable')).toContainText('Fable limit');
        await expect(card.getByTestId('meter-fable')).toContainText('64%');
        await expect(page.getByTestId('usage-card').filter({ hasText: 'Work' }).getByTestId('meter-fable')).toHaveCount(0);
    });

    test('lets a person cover a shared account at its limit with an own account until the reset', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            const five = props.accounts[0].current.fiveHour;
            five.percent = 100;
            five.status = 'rejected';
            props.accounts[0].coverUntil = five.resetsAt;
        });
        yak.answer('POST', '/usage/accounts/*/cover', () => {
            yak.props.accounts[0].coverUntil = null;
            yak.props.accounts[0].cover = { accountName: 'Personal', ownerName: 'Jane Cooper', isMine: true, until: yak.props.accounts[0].current.fiveHour.resetsAt, canStop: true };
        });
        const card = page.getByTestId('usage-card').first();

        await card.getByTestId('cover-open').click();
        const dialog = page.getByRole('dialog', { name: 'Cover Yak until 10:20' });
        await expect(dialog).toContainText('Threads keep waiting for the reset.');
        await expect(dialog.getByTestId('cover-option')).toHaveText([/Personal/, /Work/]);
        await dialog.getByTestId('cover-option').filter({ hasText: 'Personal' }).click();
        await dialog.getByRole('button', { name: 'Cover until 10:20' }).click();

        const sent = await yak.waitForSent('POST', `/usage/accounts/${yak.props.accounts[0].id}/cover`);
        expect(sent.body).toMatchObject({ account_id: yak.props.accounts.find((account: { name: string }) => account.name === 'Personal').id });
        await expect(dialog).toBeHidden();
        await expect(card.getByTestId('usage-chip')).toHaveText('Covered by Personal');
        await expect(card.getByTestId('cover-callout')).toContainText('Reviews run on Personal until 10:20. Covered by you.');
        await expect(card.getByTestId('limit-callout')).toHaveCount(0);
    });

    test('shows who covers a shared account and lets them stop, and the covering account says so', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            const until = props.accounts[0].current.fiveHour.resetsAt;
            props.accounts[0].cover = { accountName: 'Work', ownerName: 'Priya Patel', isMine: false, until, canStop: false };
            props.accounts[2].covering = [{ sharedName: 'Yak', until }];
        });

        await expect(page.getByTestId('usage-card').first().getByTestId('cover-callout')).toContainText('Covered by Priya Patel.');
        await expect(page.getByTestId('cover-stop')).toHaveCount(0);
        await expect(page.getByTestId('usage-card').filter({ hasText: 'Work' }).getByTestId('covering-callout')).toHaveText("Covering Yak's reviews until 10:20.");
    });

    test('does not offer a cover to a person without an own account that works', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            props.accounts[0].coverUntil = props.accounts[0].current.fiveHour.resetsAt;
            props.coverAccountIds = [];
        });

        await expect(page.getByTestId('cover-open')).toHaveCount(0);
    });

    test('shows an account that stopped working with its last reading and a way to fix it', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            props.accounts[2].status = 'invalid';
        });
        const card = page.getByTestId('usage-card').filter({ hasText: 'Work' });

        await expect(card.getByTestId('usage-chip')).toHaveText('Stopped working');
        await expect(card).toContainText('Last reading, Mar 2 at 09:24');
        await expect(card.getByRole('link', { name: 'Open account settings' })).toHaveAttribute('href', '/settings/claude-accounts');
    });

    test('asks for a first task when an account has no reading', async ({ yak, page }) => {
        await yak.open(page_, (props) => {
            Object.assign(props.accounts[2], { readAt: null, current: { fiveHour: null, sevenDay: null }, weeks: [], windows: [], weeklySeries: [], pace: null });
        });
        const card = page.getByTestId('usage-card').filter({ hasText: 'Work' });

        await expect(card).toContainText('No reading yet');
        await expect(card.getByTestId('no-reading-callout')).toContainText('The numbers appear within a minute of it starting.');
    });
});

test.describe('the last five weeks', () => {
    test('counts what is above the threshold and follows the threshold control', async ({ yak, page }) => {
        await yak.open(page_);
        const yakRow = page.getByTestId('comparison-row').first();

        await expect(page.getByTestId('comparison-table')).toContainText('5-hour windows at 90%+');
        const at90 = await yakRow.getByTestId('windows-above').innerText();
        await page.getByRole('button', { name: '75%' }).click();
        await expect(page.getByTestId('comparison-table')).toContainText('5-hour windows at 75%+');
        await expect(yakRow.getByTestId('windows-above')).not.toHaveText(at90);
        await page.getByRole('button', { name: '100%' }).click();
        await expect(page.getByTestId('comparison-table')).toContainText('5-hour windows at 100%');
        await expect(page.getByTestId('comparison-table')).not.toContainText('at 100%+');
    });

    test('draws the chart of the picked account', async ({ yak, page }) => {
        await yak.open(page_);

        await expect(page.getByTestId('chart-title')).toHaveText('Yak, last 5 weeks');
        await page.getByTestId('comparison-row').filter({ hasText: 'Work' }).getByRole('button').click();
        await expect(page.getByTestId('chart-title')).toHaveText('Work, last 5 weeks');
        await expect(page.getByTestId('weeks-table')).toContainText('Work by week');
        await expect(page.getByTestId('comparison-row').filter({ hasText: 'Work' })).toHaveAttribute('data-selected', 'true');
    });

    test('has no 5-hour plot for a plan with a weekly limit only', async ({ yak, page }) => {
        await yak.open(page_);
        const chart = page.getByTestId('chart-card');

        await expect(chart).toContainText('5-hour windows, peak of each');
        await page.getByTestId('comparison-row').filter({ hasText: 'Personal' }).getByRole('button').click();
        await expect(chart).toContainText('Personal, last 5 weeks');
        await expect(chart).not.toContainText('5-hour windows, peak of each');
        await expect(chart).not.toContainText('Below');
        await expect(page.getByTestId('comparison-row').filter({ hasText: 'Personal' })).toContainText('No 5-hour limit');
    });

    test('explains a 5-hour window when the pointer is over it', async ({ yak, page }) => {
        await yak.open(page_);
        const svg = page.getByTestId('usage-chart').locator('svg');
        await svg.scrollIntoViewIfNeeded();
        const box = (await svg.boundingBox())!;

        await page.mouse.move(box.x + box.width * 0.6, box.y + box.height * 0.8);

        await expect(page.getByTestId('usage-tooltip')).toContainText('5-hour peak');
        await expect(page.getByTestId('usage-tooltip')).toContainText('Weekly use after it');
    });

    test('says the history is still filling in', async ({ yak, page }) => {
        await yak.open('usage-limits/filling');

        await expect(page.getByTestId('history-filling')).toContainText('History is filling in');
        await expect(page.getByTestId('history-filling')).toContainText('Days recorded');
        await expect(page.getByTestId('shared-only')).toContainText('Your tasks run on the shared Yak account');
        await expect(page.getByTestId('shared-only').getByRole('button', { name: 'Add an account' })).toBeVisible();
    });

    test('has an empty state without any account', async ({ yak, page }) => {
        await yak.open('usage-limits/empty');

        await expect(page.getByTestId('no-accounts')).toContainText('No accounts to show');
    });

    test('lists every week of the picked account, newest first', async ({ yak, page }) => {
        await yak.open(page_);
        const rows = page.getByTestId('weeks-table').locator('tbody tr');

        await expect(rows).toHaveCount(5);
        await expect(rows.first()).toContainText('This week');
        await expect(rows.first()).toContainText('so far');
    });
});

test.describe('on a phone', () => {
    test.use({ viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true });

    test('stacks the cards and turns the tables into lists', async ({ yak, page }) => {
        await yak.open(page_);

        await expect(page.getByTestId('comparison-list')).toBeVisible();
        await expect(page.getByTestId('comparison-table')).toHaveCount(0);
        await page.getByTestId('comparison-row').filter({ hasText: 'Work' }).click();
        await expect(page.getByTestId('chart-title')).toHaveText('Work, last 5 weeks');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(375);
    });
});

test.describe('where the usage of an account goes', () => {
    test('splits the account into the four kinds of work with their shares', async ({ yak, page }) => {
        await yak.open(page_);
        const section = page.getByTestId('usage-breakdown');

        await expect(section.getByTestId('breakdown-total')).toHaveText('$83.00');
        await expect(section.getByTestId('breakdown-row')).toHaveText([/Deep reviews\s*12\s*\$4\.25\s*\$51\.00\s*61%/, /Fast reviews\s*30/, /Thread work\s*25/, /Setup\s*4/]);
        await section.getByRole('button', { name: 'Work', exact: true }).click();
        await expect(section.getByTestId('breakdown-total')).toHaveText('$9.00');
        await expect(section.getByRole('button', { name: 'Deep reviews' })).toBeDisabled();
    });

    test('opens deep reviews in place with their parts, models and pull requests, ten at a time', async ({ yak, page }) => {
        await yak.open(page_);
        const section = page.getByTestId('usage-breakdown');

        await section.getByRole('button', { name: 'Deep reviews' }).click();
        const sent = await yak.waitForSent('GET', '/usage');
        expect(sent.query).toMatchObject({ 'detail[group]': 'deep', 'detail[days]': '14', 'detail[limit]': '10' });

        const detail = section.getByTestId('usage-detail');
        await expect(detail).toContainText('By part');
        await expect(detail).toContainText('Proving findings');
        await expect(detail).toContainText('Opus 5.5');
        await expect(detail.getByTestId('usage-item')).toHaveCount(10);
        await expect(detail.getByTestId('usage-item').first()).toContainText('Pull request 12');
        await expect(detail.getByRole('link', { name: 'Pull request 12' })).toHaveAttribute('href', /^\/pr-reviews\/for\/acme\/api\/812/);
        await expect(detail).toContainText('Showing 10 of 12, most usage first');

        await detail.getByTestId('usage-more').click();
        expect((await yak.waitForSent('GET', '/usage', 2)).query).toMatchObject({ 'detail[limit]': '20' });

        await section.getByRole('button', { name: 'Deep reviews' }).click();
        await expect(detail).toHaveCount(0);
    });
});
