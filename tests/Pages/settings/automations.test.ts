import type { Page } from 'playwright/test';
import { expect, test } from '../support/yak.ts';
import { flash } from './helpers.ts';

type Row = { id: string; name: string; isActive: boolean };
const rowNamed = (yak: { props: { automations: Row[] } }, name: string): Row => yak.props.automations.find((row) => row.name === name) as Row;

test.describe('the automations of a team', () => {
    test('saves a new name from the edit dialog and opens the history of runs', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'Monday digest');
        yak.answer('PATCH', `/automations/${row.id}`, (sent) => {
            row.name = sent.body.name;
        });
        yak.answer('GET', `/automations/${row.id}/runs`, {
            json: { runs: [{ id: 1, state: 'waiting', headline: 'The last run is still working.', at: '2026-03-02T09:00:00+00:00', threadId: null }] },
        });

        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-change').click();
        await expect(page.getByTestId('automation-edit')).toBeVisible();
        await page.getByTestId('automation-name').fill('Tuesday report');
        await page.getByTestId('automation-save').click();

        expect((await yak.waitForSent('PATCH', `/automations/${row.id}`)).body).toMatchObject({ name: 'Tuesday report', prompt: 'Look at the weekly report and tell me what changed.' });
        await expect(page.getByTestId('automation-row').getByText('Tuesday report')).toBeVisible();

        await page.getByTestId('automation-history').click();
        await expect(page.getByRole('dialog', { name: 'Runs of Tuesday report' })).toBeVisible();
        await expect(page.getByTestId('automation-runs')).toContainText('The last run is still working.');
    });

    test('says what happened each time a person tries it now', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'Monday digest');
        yak.answer('POST', `/automations/${row.id}/run-now`, () => {
            flash(yak, { success: 'It started a run.' });
        });

        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-try').click();
        await expect(page.getByLabel('Notifications').getByText('It started a run.')).toBeVisible();
        expect((await yak.waitForSent('POST', `/automations/${row.id}/run-now`)).body).toMatchObject({ revision: expect.any(String) });

        yak.answer('POST', `/automations/${row.id}/run-now`, () => {
            flash(yak, { error: 'The last run is still working.' });
        });
        await page.getByTestId('automation-try').click();
        await expect(page.getByLabel('Notifications').getByText('The last run is still working.')).toBeVisible();
    });

    test('shows a toast and keeps the draft off when it changed behind the open page', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const draft = rowNamed(yak, 'Weekly report');
        yak.answer('POST', `/automations/${draft.id}/toggle`, () => {
            yak.props.errors = { revision: 'This draft changed. Look at it again.' };
        });

        await page.getByTestId('draft-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${draft.id}/toggle`)).body).toMatchObject({ on: true, revision: expect.any(String) });
        await expect(page.getByLabel('Notifications').getByText('This draft changed. Look at it again.')).toBeVisible();
        await expect(page.getByTestId('automation-draft')).toBeVisible();
    });

    test('a draft allows changes from a picker that searches and filters by connection', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.connections = [
                { id: 1, name: 'Linear', slug: 'linear', tools: [{ name: 'save_comment', description: '', isRead: false }, { name: 'delete_comment', description: '', isRead: false }, { name: 'save_issue', description: '', isRead: false }] },
                { id: 2, name: 'Slack (Mathias)', slug: 'slack', tools: [{ name: 'slack_send_message', description: '', isRead: false }] },
            ];
        });
        const draft = rowNamed(yak, 'Weekly report');
        yak.answer('POST', `/automations/${draft.id}/toggle`, () => {});
        const picker = page.getByTestId('automation-draft').getByTestId('write-picker');

        await expect(picker.getByTestId('write-picker-summary')).toHaveText('Changes nothing');
        await picker.getByTestId('write-picker-toggle').click();
        await picker.getByTestId('write-picker-search').fill('comment');
        await expect(picker.getByTestId('write-picker-tool')).toHaveText(['Delete commentRemoves', 'Save comment']);
        await picker.getByTestId('write-picker-all').click();
        await picker.getByTestId('write-picker-search').fill('');
        await picker.getByTestId('write-picker-filter-Slack (Mathias)').click();
        await picker.getByRole('checkbox', { name: 'Send message' }).click();
        await picker.getByTestId('write-picker-filter-allowed').click();
        await expect(picker.getByTestId('write-picker-tool')).toHaveCount(3);
        await picker.getByTestId('write-picker-toggle').click();
        await expect(picker.getByTestId('write-picker-summary')).toHaveText('May change things: Linear 2, Slack 1');

        await page.getByTestId('draft-turn-on').click();
        expect((await yak.waitForSent('POST', `/automations/${draft.id}/toggle`)).body.allowedWrites.sort()).toEqual(['linear.delete_comment', 'linear.save_comment', 'slack.slack_send_message']);
    });

    test('shows the notice in place of the switch of a call automation that is off, in a Mac session', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.isDesktopSession = true;
            const rows = props.automations as Row[] & { trigger: string }[];
            const digest = rows.find((row) => row.name === 'Monday digest') as Row & { trigger: string };
            digest.trigger = 'call';
            digest.isActive = false;
            const draft = rows.find((row) => row.name === 'Weekly report') as Row & { trigger: string };
            draft.trigger = 'call';
        });

        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('desktop-notice')).toContainText('Use your browser for this');
        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('automation-switch')).toHaveCount(0);
        await expect(page.getByTestId('automation-draft').getByTestId('desktop-notice')).toContainText('Use your browser for this');
        await expect(page.getByTestId('draft-turn-on')).toHaveCount(0);
        await expect(page.getByTestId('automation-row').filter({ hasText: 'A very long name' }).getByTestId('automation-switch')).toBeVisible();
    });

    test('keeps the disabled switch, without the notice, of a call automation that the person may not change', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.isDesktopSession = true;
            const digest = (props.automations as (Row & { trigger: string; canEdit: boolean })[]).find((row) => row.name === 'Monday digest') as Row & { trigger: string; canEdit: boolean };
            digest.trigger = 'call';
            digest.isActive = false;
            digest.canEdit = false;
        });

        const row = page.getByTestId('automation-row').filter({ hasText: 'Monday digest' });
        await expect(row.getByTestId('automation-switch')).toBeDisabled();
        await expect(row.getByTestId('desktop-notice')).toHaveCount(0);
    });

    test('keeps the switch of a call automation in a browser session', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            const digest = (props.automations as (Row & { trigger: string })[]).find((row) => row.name === 'Monday digest') as Row & { trigger: string };
            digest.trigger = 'call';
            digest.isActive = false;
        });

        await expect(page.getByTestId('automation-row').filter({ hasText: 'Monday digest' }).getByTestId('automation-switch')).toBeVisible();
        await expect(page.getByTestId('desktop-notice')).toHaveCount(0);
    });

    test('shows an admin only the name of a private automation of somebody else, who may turn it off and delete it', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const row = rowNamed(yak, 'My review list');
        const item = page.getByTestId('automation-name-only');

        await expect(item).toContainText('My review list');
        await expect(item).toContainText('Only Priya Shah sees what it does.');
        await expect(page.getByText('A private prompt')).toHaveCount(0);
        await expect(item.getByRole('button', { name: 'Delete My review list' })).toBeVisible();

        yak.answer('POST', `/automations/${row.id}/toggle`, () => {
            row.isActive = false;
        });
        await item.getByTestId('automation-switch').click();
        expect((await yak.waitForSent('POST', `/automations/${row.id}/toggle`)).body).toMatchObject({ on: false });
        await expect(item.getByTestId('automation-switch')).toHaveAttribute('aria-checked', 'false');
        await expect(item.getByTestId('automation-switch')).toHaveAttribute('title', 'Only Priya Shah can turn it on');

        yak.answer('DELETE', `/automations/${row.id}`, () => {
            yak.props.automations = yak.props.automations.filter((each: Row) => each.id !== row.id);
        });
        await item.getByTestId('name-only-delete').click();
        await page.getByRole('alertdialog').getByRole('button', { name: 'Delete' }).click();
        await yak.waitForSent('DELETE', `/automations/${row.id}`);
        await expect(page.getByTestId('automation-name-only')).toHaveCount(0);
        await expect(page.getByTestId('automation-draft')).toBeVisible();
    });
});

test.describe('who an automation is for', () => {
    test('lists the ones of the team, then the private ones, then the built-in jobs', async ({ yak, page }) => {
        await yak.open('settings/automations');

        await expect(page.getByTestId('automations-page').getByRole('heading', { level: 2 })).toHaveText(['Team', 'Only me', 'Private to somebody else', 'Built in']);
        await expect(page.getByTestId('team-list')).toContainText('Every day at 8:00 AM · by you');
        await expect(page.getByTestId('private-list')).toContainText('Every Monday and Thursday at 8:30 AM');
    });

    test('a new one is for its person, and one for the team takes a shared account', async ({ yak, page }) => {
        await yak.open('settings/automations');
        yak.answer('POST', '/automations', () => {});
        const box = page.getByTestId('automation-prompt-box');
        const account = box.getByRole('button', { name: 'Claude account' });

        await expect(box.getByRole('button', { name: 'Only me' })).toHaveAttribute('aria-pressed', 'true');
        await expect(account).toContainText('My Claude account');
        await account.click();
        await page.getByRole('menu').getByText('My Claude account', { exact: true }).click();

        await box.getByRole('button', { name: 'Team' }).click();
        await expect(box).toContainText('Everyone sees it and the threads it opens.');
        await expect(account).toContainText('Yak Acme');
        await page.getByTestId('automation-text').fill('Every morning, look at the failed jobs');
        await page.getByTestId('automation-set-up').click();

        expect((await yak.waitForSent('POST', '/automations')).body).toMatchObject({ is_private: false, claude_account_id: '', timezone: 'UTC' });
    });

    test('says what it means to open one to the team, and to take it back', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const dialog = page.getByTestId('automation-edit');

        await page.getByRole('button', { name: /Stuck issues/ }).first().click();
        await page.getByTestId('private-list').getByTestId('automation-change').click();
        await expect(dialog).toContainText('Only you get the message when it finds something.');
        await dialog.getByRole('button', { name: 'Team' }).click();
        await expect(dialog).toContainText('From the next run: it runs on Yak Acme, the shared account, in place of My Claude account. Threads it already opened stay private.');
        await expect(dialog.getByRole('checkbox', { name: 'Priya Shah' })).toBeVisible();
        yak.answer('PATCH', `/automations/${rowNamed(yak, 'Stuck issues').id}`, () => {});
        await page.getByTestId('automation-save').click();
        expect((await yak.waitForSent('PATCH', `/automations/${rowNamed(yak, 'Stuck issues').id}`)).body).toMatchObject({ isPrivate: false });
    });

    test('cannot be the team without a shared account, or private for somebody else', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.picker.accounts = props.picker.accounts.filter((account: { isSystem: boolean }) => !account.isSystem);
            props.teamAccountIds = { '': null };
            Object.assign(props.automations.find((row: Row) => row.name === 'Monday digest'), { isMine: false, createdBy: 'Priya Shah', canMakePrivate: false });
        });

        await expect(page.getByTestId('automation-who').getByRole('button', { name: 'Team' })).toBeDisabled();
        await expect(page.getByTestId('automation-who')).toContainText('Team needs a shared account, and Yak has none yet. An admin can add one.');

        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-change').click();
        await expect(page.getByTestId('automation-edit').getByRole('button', { name: 'Only me' })).toBeDisabled();
    });
});

test.describe('the schedule', () => {
    const openSchedule = async (page: Page) => {
        await page.getByRole('button', { name: /Monday digest/ }).first().click();
        await page.getByTestId('automation-change').click();

        return page.getByTestId('automation-schedule');
    };

    test('takes days and a typed time, and shows the next runs', async ({ yak, page }) => {
        await yak.open('settings/automations');
        await page.clock.setFixedTime('2027-03-10T10:20:00Z');
        const id = rowNamed(yak, 'Monday digest').id;
        yak.answer('PATCH', `/automations/${id}`, () => {});
        const schedule = await openSchedule(page);
        const summary = page.getByTestId('schedule-summary');

        await schedule.getByRole('button', { name: 'Weekdays' }).click();
        await schedule.getByRole('button', { name: 'Tuesday' }).click();
        await page.getByTestId('schedule-time').fill('830p');
        await page.getByTestId('schedule-time').press('Enter');
        await expect(summary).toContainText('Every Monday, Wednesday, Thursday and Friday at 8:30 PM');
        await expect(summary.getByRole('listitem')).toHaveText(['Today 8:30 PM', 'Tomorrow 8:30 PM', 'Friday 8:30 PM']);

        await schedule.getByRole('button', { name: 'AM', exact: true }).click();
        await page.getByTestId('schedule-time').fill('soon');
        await page.getByTestId('schedule-time').blur();
        await expect(page.getByTestId('schedule-time')).toHaveValue('8:30');
        await page.getByTestId('schedule-time').press('ArrowUp');
        await expect(summary).toContainText('at 8:45 AM');
        await schedule.getByRole('slider', { name: 'Time of day' }).press('ArrowLeft');
        await expect(summary).toContainText('at 8:30 AM');

        await page.getByTestId('automation-save').click();
        expect((await yak.waitForSent('PATCH', `/automations/${id}`)).body).toMatchObject({ schedule: { every: 'week', at: '08:30', daysOfWeek: [1, 3, 4, 5] }, timezone: 'UTC' });
    });

    test('runs hourly or on a day of the month', async ({ yak, page }) => {
        await yak.open('settings/automations');
        const schedule = await openSchedule(page);

        await schedule.getByRole('button', { name: 'Monthly' }).click();
        await schedule.getByRole('button', { name: '15', exact: true }).click();
        await expect(page.getByTestId('schedule-summary')).toContainText('On the 15th of every month at 8:00 AM');
        await schedule.getByRole('button', { name: 'Hourly' }).click();
        await schedule.getByRole('slider', { name: 'Minutes past the hour' }).press('ArrowRight');
        await expect(page.getByTestId('schedule-summary')).toContainText('Every hour, 5 minutes past');
        await expect(page.getByTestId('automation-edit')).toContainText('Every hour needs 24.');
        await expect(page.getByTestId('schedule-zone')).toHaveCount(0);
    });

    test('keeps the time zone out of the way until it differs', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.automations.find((row: Row) => row.name === 'Monday digest').timezone = 'Asia/Tokyo';
        });
        await expect(page.getByTestId('team-list')).toContainText('Every day at 8:00 AM in Tokyo (11:00 PM for you)');
        await openSchedule(page);
        const zone = page.getByTestId('schedule-zone');

        await expect(zone).toContainText('Set in Tokyo time. The runs above are in your time.');
        await zone.getByRole('button', { name: 'Use my time zone' }).click();
        await expect(zone).toContainText('In your local time.');
        await zone.getByRole('button', { name: 'Use another' }).click();
        await expect(zone.getByRole('combobox', { name: 'Time zone' })).toBeVisible();
    });

    test.describe('on a 24-hour clock', () => {
        test.use({ locale: 'en-GB' });

        test('has no halves of the day', async ({ yak, page }) => {
            await yak.open('settings/automations');
            const schedule = await openSchedule(page);

            await expect(page.getByTestId('schedule-time')).toHaveValue('08:00');
            await expect(schedule.getByRole('group', { name: 'Half of the day' })).toHaveCount(0);
            await page.getByTestId('schedule-time').fill('20.30');
            await page.getByTestId('schedule-time').press('Enter');
            await expect(page.getByTestId('schedule-summary')).toContainText('Every day at 20:30');
        });
    });
});

test.describe('the jobs that Yak starts by itself', () => {
    const builtIn = (yak: { props: { builtIns: BuiltIn[] } }, id: string): BuiltIn => yak.props.builtIns.find((row) => row.id === id) as BuiltIn;
    type BuiltIn = { id: string; isActive: boolean; canEdit: boolean; setUpUrl: string | null; repositories: { slug: string; isExcluded: boolean }[] };

    test('an admin turns one off, and it keeps its history', async ({ yak, page }) => {
        await yak.open('settings/automations');
        yak.answer('PATCH', '/automations/built-in/ci-failure', (sent) => {
            builtIn(yak, 'ci-failure').isActive = sent.body.on;
        });
        yak.answer('GET', '/automations/built-in/ci-failure/runs', {
            json: { runs: [{ id: 1, state: 'quiet', headline: 'No PR: Fix the cache key of the lint job', at: '2026-03-02T09:00:00+00:00', threadId: null }] },
        });
        const row = page.getByTestId('built-in-row').filter({ hasText: 'Fix CI failures' });

        await expect(row).toContainText('PR #482: Pin the Node version in the build job');
        await row.getByTestId('built-in-switch').click();
        expect((await yak.waitForSent('PATCH', '/automations/built-in/ci-failure')).body).toEqual({ on: false });
        await expect(row.getByTestId('built-in-switch')).toHaveAttribute('aria-checked', 'false');

        await row.getByRole('button', { name: /Fix CI failures/ }).first().click();
        await row.getByTestId('built-in-history').click();
        await expect(page.getByRole('dialog', { name: 'Runs of Fix CI failures' })).toContainText('No PR: Fix the cache key of the lint job');
    });

    test('an admin keeps one out of a repository', async ({ yak, page }) => {
        await yak.open('settings/automations');
        yak.answer('PATCH', '/automations/built-in/flaky-test', (sent) => {
            builtIn(yak, 'flaky-test').repositories.forEach((repository) => {
                repository.isExcluded = sent.body.excludedRepositories.includes(repository.slug);
            });
        });
        const row = page.getByTestId('built-in-row').filter({ hasText: 'Fix flaky tests' });

        await row.getByRole('button', { name: /Fix flaky tests/ }).first().click();
        await expect(row.getByTestId('built-in-repositories')).toContainText('All2 repositories');
        await row.getByTestId('built-in-repositories').click();
        await page.getByRole('checkbox', { name: 'acme/docs' }).click();
        await expect(page.getByText('Works in 1 of 2')).toBeVisible();
        await page.getByTestId('built-in-repositories-save').click();

        expect((await yak.waitForSent('PATCH', '/automations/built-in/flaky-test')).body).toEqual({ excludedRepositories: ['acme/docs'] });
        await expect(page.getByRole('dialog')).toHaveCount(0);
        await expect(row.getByTestId('built-in-repositories')).toContainText('1of 2 repositories');
    });

    test('a teammate who is no admin sees them but cannot change them, and Sentry asks to be set up', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.builtIns.forEach((row: BuiltIn) => {
                row.canEdit = false;
            });
            builtIn({ props }, 'sentry').setUpUrl = '/channels';
        });

        await expect(page.getByTestId('built-in-switch')).toHaveCount(3);
        for (const toggle of await page.getByTestId('built-in-switch').all()) {
            await expect(toggle).toBeDisabled();
        }
        await expect(page.getByRole('link', { name: 'Set up Fix new Sentry issues on the Channels page' })).toBeVisible();
    });

    test.describe('the Sentry defaults', () => {
        type Summary = { activeCount: number; failedCount: number; repositoryCount: number; isConfigured: boolean };
        const openSentry = async (yak: { open: (name: string, change?: (props: any) => void) => Promise<unknown> }, change: (row: any) => void = () => {}) => {
            await yak.open('settings/automations', (props) => {
                const row = props.builtIns.find((item: { id: string }) => item.id === 'sentry');
                row.sentryAlertSummary = { activeCount: 4, failedCount: 0, repositoryCount: 2, isConfigured: true };
                change(row);
            });
        };
        const card = (page: Page) => page.getByTestId('built-in-row').filter({ hasText: 'Fix new Sentry issues' });
        const policy = { minimumLevel: 'error', eventCount: 5, window: '1d', dailyLimit: 5, includeBacklog: true };

        test('saves each default at once with all five fields', async ({ yak, page }) => {
            await openSentry(yak);
            await card(page).getByRole('button', { name: /Fix new Sentry issues/ }).first().click();
            const defaults = page.getByTestId('sentry-defaults');

            await defaults.getByRole('combobox', { name: 'Lowest level' }).click();
            await page.getByRole('option', { name: 'Fatal' }).click();
            expect((await yak.waitForSent('PUT', '/automations/built-in/sentry/policy')).body).toEqual({ ...policy, minimumLevel: 'fatal' });

            const events = defaults.getByLabel('Events before a thread starts');
            await events.fill('12');
            await events.press('Enter');
            expect((await yak.waitForSent('PUT', '/automations/built-in/sentry/policy', 2)).body).toEqual({ ...policy, minimumLevel: 'fatal', eventCount: 12 });

            await defaults.getByRole('combobox', { name: 'Window' }).click();
            await page.getByRole('option', { name: '1 week' }).click();
            expect((await yak.waitForSent('PUT', '/automations/built-in/sentry/policy', 3)).body).toMatchObject({ window: '1w' });

            const limit = defaults.getByLabel('Threads per repository per day');
            await limit.fill('0');
            await limit.press('Enter');
            await expect(limit).toHaveValue('5');
            await limit.fill('8');
            await limit.blur();
            expect((await yak.waitForSent('PUT', '/automations/built-in/sentry/policy', 4)).body).toMatchObject({ dailyLimit: 8 });

            await defaults.getByRole('checkbox', { name: /Work through unresolved issues/ }).click();
            expect((await yak.waitForSent('PUT', '/automations/built-in/sentry/policy', 5)).body).toMatchObject({ includeBacklog: false });
        });

        test('shows the defaults disabled to a teammate who is no admin', async ({ yak, page }) => {
            await openSentry(yak, (row) => {
                row.canEdit = false;
            });
            await card(page).getByRole('button', { name: /Fix new Sentry issues/ }).first().click();
            const defaults = page.getByTestId('sentry-defaults');

            await expect(defaults.getByRole('combobox', { name: 'Lowest level' })).toBeDisabled();
            await expect(defaults.getByLabel('Threads per repository per day')).toBeDisabled();
            await expect(defaults.getByRole('checkbox', { name: /Work through unresolved issues/ })).toHaveAttribute('aria-disabled', 'true');
        });

        const statusOf = async (yak: Parameters<typeof openSentry>[0], page: Page, summary: Summary) => {
            await openSentry(yak, (row) => {
                row.sentryAlertSummary = summary;
            });
            await card(page).getByRole('button', { name: /Fix new Sentry issues/ }).first().click();

            return page.getByTestId('sentry-alert-status');
        };

        test('says when the alerts are in sync', async ({ yak, page }) => {
            await expect(await statusOf(yak, page, { activeCount: 4, failedCount: 0, repositoryCount: 2, isConfigured: true })).toContainText('Alerts in sync in 4 Sentry projects, across 2 repositories');
        });

        test('says how many alerts failed', async ({ yak, page }) => {
            await expect(await statusOf(yak, page, { activeCount: 3, failedCount: 1, repositoryCount: 2, isConfigured: true })).toContainText('1 alert could not be set up: see the repository settings');
        });

        test('asks for the integration slug when Yak has none', async ({ yak, page }) => {
            const status = await statusOf(yak, page, { activeCount: 0, failedCount: 0, repositoryCount: 0, isConfigured: false });

            await expect(status).toContainText('sentry_app_slug');
            await expect(status.getByRole('link', { name: 'Sentry setup guide' })).toHaveAttribute('href', /channels\/#sentry-optional$/);
        });

        test('leaves the other built-in jobs without defaults', async ({ yak, page }) => {
            await openSentry(yak);
            await page.getByTestId('built-in-row').filter({ hasText: 'Fix CI failures' }).getByRole('button').first().click();

            await expect(page.getByTestId('sentry-defaults')).toHaveCount(0);
        });
    });

    test('an example writes the whole request, and the Linear one needs Linear', async ({ yak, page }) => {
        await yak.open('settings/automations', (props) => {
            props.automations = [];
        });

        await expect(page.getByRole('button', { name: 'Find Linear issues that got stuck' })).toHaveCount(0);
        await page.getByRole('button', { name: 'Chase stale pull requests' }).click();
        await expect(page.getByTestId('automation-text')).toHaveValue(/^Every weekday at 08:30, find open pull requests .* report nothing\.$/);
        await expect(page.getByTestId('automation-set-up')).toBeEnabled();
    });
});

test.describe('the automation that a thread proposed', () => {
    test('turns on from the card in the thread and says so afterwards', async ({ yak, page }) => {
        await yak.open('thread/automation-proposed');
        const card = yak.props.automationCard;
        yak.answer('POST', `/automations/${card.id}/toggle`, () => {
            card.isActive = true;
        });

        await expect(page.getByTestId('thread-automation-card')).toContainText('Not on yet');
        await page.getByTestId('thread-automation-who').getByRole('button', { name: 'Team' }).click();
        await page.getByTestId('thread-automation-turn-on').click();

        expect((await yak.waitForSent('POST', `/automations/${card.id}/toggle`)).body).toMatchObject({ on: true, revision: card.revision, isPrivate: false, timezone: 'UTC' });
        await expect(page.getByTestId('thread-automation-on')).toContainText('Weekly report is on.');
        await expect(page.getByTestId('thread-automation-card')).toHaveCount(0);
    });
});
