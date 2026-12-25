import type { Page } from 'playwright/test';
import type { SettingsStop } from '@/types/threads';
import { expect, test } from '../support/yak.ts';

type Yak = Parameters<Parameters<typeof test>[2]>[0]['yak'];

const at = '2026-03-02T09:41:00+00:00';
const dana = { id: 7, name: 'Dana Poe', firstName: 'Dana', initials: 'DP', avatarUrl: null, colour: 1 as const };
const sam = { id: 8, name: 'Sam Lee', firstName: 'Sam', initials: 'SL', avatarUrl: null, colour: 2 as const };

const stop = (change: Partial<SettingsStop> = {}): SettingsStop => ({
    variant: 'self',
    file: '.claude/settings.json',
    defaultBranch: 'main',
    at,
    isChangedInSession: true,
    changedByStep: { toolUseId: 'toolu_settings', isInOtherThread: false, label: null },
    changedInCommit: null,
    mainChangedIn: null,
    diff: [{ type: 'remove', text: '  "allow": ["Read"]' }, { type: 'add', text: '  "allow": ["Read", "Bash(curl:*)"]' }],
    addedAllowRules: ['Bash(curl:*)'],
    changesMoreThanAllowRules: false,
    contentHash: 'a'.repeat(64),
    canAccept: true,
    acceptBlockedReason: null,
    canReset: true,
    isCheckingAccess: false,
    resetBlockedReason: null,
    ownerThread: null,
    answerers: [dana, sam],
    ...change,
});

const run = (kind: string, status: 'pending' | 'done' | 'failed', message: string | null = null) => ({ id: 21, kind, status, message, result: null, startedAt: '2026-03-02T09:42:00+00:00', finishedAt: status === 'pending' ? null : '2026-03-02T09:43:00+00:00' });

/** Pictures of the card for a person to look at, taken only when asked for. */
async function shoot(page: Page, name: string): Promise<void> {
    if (process.env.SETTINGS_CARD_SHOTS) {
        await page.screenshot({ path: `${process.env.SETTINGS_CARD_SHOTS}/settings-card-${name}.png`, animations: 'disabled' });
    }
}

const card = (page: Page) => page.getByTestId('settings-stop-card');

/** The thread whose settings check stopped it, with the step that changed the file in its conversation. */
async function openStopped(yak: Yak, page: Page, change: Partial<SettingsStop> = {}, more: (props: Record<string, unknown>) => void = () => {}): Promise<void> {
    await yak.open('thread/conversation/held-step', (props) => {
        props.settingsStop = stop(change);
        more(props);
    });
    await expect(page.getByTestId('thread-event-state')).toHaveAttribute('data-status', 'live');
    yak.append('entry', { role: 'assistant', messageId: 'm-settings', blocks: [{ type: 'tool_use', id: 'toolu_settings', name: 'Edit', input: { file_path: '/workspace/.claude/settings.json', old_string: '["Read"]', new_string: '["Read", "Bash(curl:*)"]' } }] });
    yak.append('auto_mode.off', { cause: 'the Claude settings changed', setting: '.claude/settings.json: changed during the session', blocked: true, settingsChanged: true });
    // The card is drawn anew when the line of the event arrives, so an element found before that is gone.
    await expect(page.getByTestId('thread-event-state')).toHaveAttribute('data-item-keys', /auto-mode-off:/);
    await expect(card(page)).toBeVisible();
}

test('the card says what Claude changed, which step changed it, and why Yak stopped', async ({ yak, page }) => {
    await openStopped(yak, page);

    await expect(card(page).getByRole('heading')).toHaveText('Turn stopped: Claude changed its own settings');
    await expect(card(page)).toContainText('Step “Edit .claude/settings.json” · 9:41 AM · Show step');
    await expect(card(page).locator('[data-type="add"]')).toContainText('"allow": ["Read", "Bash(curl:*)"]');
    await expect(card(page)).toContainText('Claude may not widen its own permissions. Until the settings match main, Yak runs nothing in this thread.');
    await expect(card(page).getByRole('button', { name: 'Accept change…' })).toBeVisible();
    await expect(card(page).getByRole('button', { name: 'Reset settings…' })).toBeVisible();
    await expect(page.getByTestId('auto-mode-blocked')).toHaveCount(0);

    await card(page).getByRole('button', { name: 'Show step' }).click();
    await expect(page.locator('[data-step-anchor="edits:m-settings"]').locator(':scope > *').first()).toBeInViewport();
});

test('accepting shows what it does, sends the change the person saw, and the card folds to one line', async ({ yak, page }) => {
    // The run starts with the request: a reload before the click must not show it yet.
    yak.answer('POST', '/threads/thread01/settings/accept', () => {
        yak.props.actionRuns = { 'settings.accept': run('settings.accept', 'pending', 'Checking the branch on GitHub') };

        return { status: 202, json: {} };
    });
    await openStopped(yak, page);

    await page.getByTestId('settings-accept').click();
    const panel = page.getByTestId('settings-accept-panel');
    await expect(panel).toBeFocused();
    await expect(panel).toContainText('Accept this change for this thread?');
    await expect(panel).toContainText('Claude may run Bash(curl:*) without asking.');
    await expect(panel).toContainText('The session goes on. The held step “Push branch yak/fix-ci” stays open.');
    await expect(panel).toContainText('Nothing is committed. Other threads keep the settings on main.');
    await expect(panel).toContainText('If Claude changes the file again, Yak stops again.');
    await shoot(page, 'accept-panel');

    await panel.getByTestId('settings-accept-confirm').click();
    await expect.poll(() => yak.sentTo('POST', '/threads/thread01/settings/accept').at(-1)?.body).toEqual({ hash: 'a'.repeat(64) });
    await expect(panel.getByTestId('settings-accept-confirm')).toHaveText('Accepting…');

    yak.props.settingsStop = null;
    yak.props.actionRuns = { 'settings.accept': run('settings.accept', 'done') };
    yak.append('action', { kind: 'settings.accepted', actor: dana, forPerson: null, text: 'Bash(curl:*)' });
    yak.append('hold', { open: true });
    await expect(card(page)).toHaveCount(0);
    await expect(page.getByTestId('settings-resolved')).toHaveText(/Settings change accepted by Dana · Bash\(curl:\*\) allowed in this thread/);
});

test('a change that is no longer the one the person saw loads the card again', async ({ yak, page }) => {
    yak.answer('POST', '/threads/thread01/settings/accept', { status: 409, json: { message: 'The settings changed again. Check the new change.' } });
    await openStopped(yak, page);

    await page.getByTestId('settings-accept').click();
    yak.props.settingsStop = stop({ contentHash: 'b'.repeat(64), diff: [{ type: 'add', text: '  "allow": ["Bash"]' }], addedAllowRules: ['Bash'] });
    await page.getByTestId('settings-accept-confirm').click();

    await expect(card(page)).toContainText('The settings changed again. Check the new change.');
    await expect(card(page).locator('[data-type="add"]')).toContainText('["Bash"]');
    await expect(page.getByTestId('settings-accept')).toBeVisible();
});

test('a change the server refuses closes the question and shows why', async ({ yak, page }) => {
    yak.answer('POST', '/threads/thread01/settings/accept', { status: 422, json: { message: 'The settings file cannot be read, so the change cannot be accepted.' } });
    await openStopped(yak, page);

    await page.getByTestId('settings-accept').click();
    yak.props.settingsStop = stop({ canAccept: false, acceptBlockedReason: 'unreadable' });
    await page.getByTestId('settings-accept-confirm').click();

    await expect(card(page)).toContainText('The settings file can’t be read, so the change can’t be accepted.');
    await expect(page.getByTestId('settings-accept-panel')).toHaveCount(0);
    await expect(page.getByTestId('settings-accept')).toHaveCount(0);
});

test('a reset ticks its three steps off and ends in one line', async ({ yak, page }) => {
    await openStopped(yak, page, {}, (props) => { props.allowances = [{ id: 'a1', scope: 'push', by: dana, at: '2026-03-02T09:35:00+00:00', canRemove: true }, { id: 'a2', scope: 'npm', by: sam, at: '2026-03-02T09:35:00+00:00', canRemove: true }]; });

    await page.getByTestId('settings-reset').click();
    const panel = page.getByTestId('settings-reset-panel');
    await expect(panel).toBeFocused();
    await expect(panel).toContainText('Restore .claude/settings.json from main');
    await expect(panel).toContainText('End the held step “Push branch yak/fix-ci”');
    await expect(panel).toContainText('Claude’s working memory and 2 allowed statements end.');
    await expect(panel.getByTestId('settings-reset-steps')).toHaveAttribute('aria-live', 'polite');
    await shoot(page, 'reset-panel');

    yak.answer('POST', '/threads/thread01/settings/reset', () => {
        yak.props.actionRuns = { 'settings.reset': run('settings.reset', 'pending', 'Ending the held steps') };
    });
    await panel.getByTestId('settings-reset-confirm').click();
    await expect.poll(() => yak.sentTo('POST', '/threads/thread01/settings/reset').length).toBe(1);
    await expect(panel.locator('[data-state]')).toHaveCount(3);
    await expect.poll(async () => panel.locator('[data-state]').evaluateAll((marks) => marks.map((mark) => mark.getAttribute('data-state')))).toEqual(['done', 'working', 'todo']);
    await shoot(page, 'reset-running');

    yak.props.settingsStop = null;
    yak.props.actionRuns = { 'settings.reset': run('settings.reset', 'done') };
    yak.append('action', { kind: 'settings.reset', actor: dana, forPerson: null, text: null });
    yak.append('hold', { open: true });
    await expect(card(page)).toHaveCount(0);
    await expect(page.getByTestId('settings-resolved')).toHaveText(/Settings reset by Dana · fresh session/);
    await expect(page.getByTestId('auto-mode-blocked')).toHaveCount(0);
    await shoot(page, 'reset-done');
});

test('cancelling a panel gives the focus back to its button', async ({ yak, page }) => {
    await openStopped(yak, page);

    await page.getByTestId('settings-reset').click();
    await page.getByTestId('settings-reset-panel').getByRole('button', { name: 'Cancel' }).click();

    await expect(page.getByTestId('settings-reset')).toBeFocused();
});

test('a failed reset says why and offers to try again', async ({ yak, page }) => {
    await openStopped(yak, page, {}, (props) => { props.actionRuns = { 'settings.reset': run('settings.reset', 'failed', 'Couldn’t check the branch on GitHub. Nothing was changed.') }; });

    await expect(page.getByTestId('settings-stop-failure')).toHaveText('Couldn’t check the branch on GitHub. Nothing was changed.');
    await card(page).scrollIntoViewIfNeeded();
    await shoot(page, 'reset-failed');
    await expect(page.getByTestId('settings-accept')).toBeVisible();
    await page.getByTestId('settings-stop-retry').click();
    await expect.poll(() => yak.sentTo('POST', '/threads/thread01/settings/reset').length).toBe(1);
});

for (const [kind, name] of [['settings.reset', 'reset'], ['settings.accept', 'accept']] as const) {
    test(`a ${name} that fails while its panel is open closes the panel and says why`, async ({ yak, page }) => {
        yak.answer('POST', `/threads/thread01/settings/${name}`, () => {
            yak.props.actionRuns = { [kind]: run(kind, 'pending') };

            return name === 'accept' ? { status: 202, json: {} } : undefined;
        });
        await openStopped(yak, page);
        await page.getByTestId(`settings-${name}`).click();
        await page.getByTestId(`settings-${name}-confirm`).click();
        await expect(page.getByTestId(`settings-${name}-confirm`)).toBeDisabled();
        await expect(page.getByTestId(`settings-${name}-confirm`)).toHaveText(name === 'reset' ? 'Resetting…' : 'Accepting…');

        yak.props.actionRuns = { [kind]: run(kind, 'failed', 'GitHub did not answer.') };
        yak.append('hold', { open: true });

        await expect(page.getByTestId('settings-stop-failure')).toHaveText('GitHub did not answer.');
        await expect(page.getByTestId(`settings-${name}-panel`)).toHaveCount(0);
        await expect(page.getByTestId('settings-stop-retry')).toBeFocused();
    });
}

test('a failed accept keeps the change on the card, and trying again asks first', async ({ yak, page }) => {
    await openStopped(yak, page, {}, (props) => { props.actionRuns = { 'settings.accept': run('settings.accept', 'failed', 'Couldn’t check the branch on GitHub. Nothing was changed.') }; });

    await expect(page.getByTestId('settings-stop-failure')).toHaveAttribute('role', 'alert');
    await expect(page.getByTestId('settings-stop-diff')).toBeVisible();
    await page.getByTestId('settings-stop-retry').click();

    const panel = page.getByTestId('settings-accept-panel');
    await expect(panel).toBeFocused();
    await expect(panel).toContainText('Claude may run Bash(curl:*) without asking.');
    expect(yak.sentTo('POST', '/threads/thread01/settings/accept')).toHaveLength(0);

    await panel.getByRole('button', { name: 'Cancel' }).click();
    await expect(page.getByTestId('settings-stop-retry')).toBeFocused();
});

test('the change shows the lines around it and where lines are left out', async ({ yak, page }) => {
    await openStopped(yak, page, { diff: [{ type: 'context', text: '  "deny": [' }, { type: 'remove', text: '    "Bash(curl:*)"' }, { type: 'gap', text: '' }, { type: 'context', text: '  "allow": [' }, { type: 'add', text: '    "Bash(curl:*)"' }] });

    await expect.poll(async () => page.getByTestId('settings-stop-diff').locator('[data-type]').evaluateAll((lines) => lines.map((line) => line.getAttribute('data-type')))).toEqual(['context', 'remove', 'gap', 'context', 'add']);
    await expect(page.getByTestId('settings-stop-diff')).toContainText('"deny": [');
});

test('a reset of another file says that it removes it', async ({ yak, page }) => {
    await openStopped(yak, page, { file: 'managed-settings.json', canAccept: false, acceptBlockedReason: 'other_file', diff: null });

    await page.getByTestId('settings-reset').click();
    await expect(page.getByTestId('settings-reset-steps')).toContainText('Remove managed-settings.json');
});

test('a failure of an action the person can no longer take hides behind the state of the stop', async ({ yak, page }) => {
    await openStopped(yak, page, { variant: 'branch', canAccept: false, canReset: false }, (props) => { props.actionRuns = { 'settings.accept': run('settings.accept', 'failed', 'No.') }; });

    await expect(page.getByTestId('settings-stop-retry')).toHaveCount(0);
    await expect(card(page)).toContainText('A reset can’t undo a commit.');
});

test('a change of more than allow rules says so before it is accepted', async ({ yak, page }) => {
    await openStopped(yak, page, { changesMoreThanAllowRules: true });

    await page.getByTestId('settings-accept').click();
    await expect(page.getByTestId('settings-accept-panel')).toContainText('The other changed settings apply too.');
});

const states: Record<string, { change: Partial<SettingsStop>; texts: string[]; buttons: string[] }> = {
    branch: {
        change: { variant: 'branch', changedByStep: null, canAccept: false, acceptBlockedReason: 'branch_commit', canReset: false, resetBlockedReason: 'branch_commit', changedInCommit: { sha: '3f9c2ab'.padEnd(40, '0'), message: 'Allow curl in CI', branch: 'yak/fix-ci', url: 'https://github.com/acme/storefront/commit/3f9c2ab' } },
        texts: ['Turn stopped: this branch changes Claude’s settings', 'Commit 3f9c2ab “Allow curl in CI” on yak/fix-ci', 'Yak only runs with the settings on main. A reset can’t undo a commit.', 'View commit', 'Revert the commit, or merge the change to main first. Then reset.'],
        buttons: [],
    },
    main: {
        change: { variant: 'main', changedByStep: null, canAccept: false, acceptBlockedReason: 'main_changed', mainChangedIn: { prNumber: 412, title: 'Allow CI tools', mergedAt: '2026-03-02T10:02:00+00:00' } },
        texts: ['Turn stopped: Claude’s settings changed on main', 'Pull request #412 “Allow CI tools”, merged to main at 10:02 AM', 'This session started with the old settings.', 'Starts a fresh session with the settings on main.'],
        buttons: ['Reset settings…'],
    },
    shared: {
        change: { changedByStep: { toolUseId: 'toolu_parent', isInOtherThread: true, label: 'Edit .claude/settings.json' }, canAccept: false, canReset: false, resetBlockedReason: 'shared_sandbox', ownerThread: { id: 'thread00', title: 'Fix flaky checkout test', url: '/threads/thread00' } },
        texts: ['Step “Edit .claude/settings.json” in the parent thread · 9:41 AM', 'This thread shares its sandbox with “Fix flaky checkout test”.', 'Open “Fix flaky checkout test”', 'Reset it there. This thread resumes too.'],
        buttons: [],
    },
    viewer: {
        change: { canAccept: false, canReset: false },
        texts: ['Dana, Sam can reset'],
        buttons: [],
    },
    checking: {
        change: { canAccept: false, canReset: false, isCheckingAccess: true, answerers: [] },
        texts: ['Checking access'],
        buttons: [],
    },
    'no-answerer': {
        change: { canAccept: false, canReset: false, answerers: [] },
        texts: ['Someone with write access can reset'],
        buttons: [],
    },
    'put-back': {
        change: { canAccept: false, acceptBlockedReason: 'put_back', diff: [], addedAllowRules: [] },
        texts: ['Turn stopped: Claude changed its own settings', 'The file was changed and put back. Claude may still use the changed version until a fresh session starts.'],
        buttons: ['Reset settings…'],
    },
    'hooks-off': {
        change: { canAccept: false, acceptBlockedReason: 'turns_hooks_off', diff: [{ type: 'add', text: '  "disableAllHooks": true' }], addedAllowRules: [] },
        texts: ['This change turns hooks off, so it can’t be accepted.'],
        buttons: ['Reset settings…'],
    },
    'differs-at-start': {
        change: { isChangedInSession: false, changedByStep: null },
        texts: ['Turn stopped: Claude’s settings differ from main', 'Yak only runs with the settings on main.'],
        buttons: ['Accept change…', 'Reset settings…'],
    },
    'auto-mode-off': {
        change: { canAccept: false, acceptBlockedReason: 'turns_auto_mode_off', diff: [{ type: 'add', text: '  "disableAutoMode": "disable"' }], addedAllowRules: [] },
        texts: ['This change turns auto mode off, so it can’t be accepted.'],
        buttons: ['Reset settings…'],
    },
    'too-large': {
        change: { canAccept: false, acceptBlockedReason: 'too_large', diff: null, contentHash: null, addedAllowRules: [] },
        texts: ['The changed file is too large to show, so it can’t be accepted.'],
        buttons: ['Reset settings…'],
    },
    unreadable: {
        change: { canAccept: false, acceptBlockedReason: 'unreadable', diff: [{ type: 'add', text: '{' }], addedAllowRules: [], changesMoreThanAllowRules: true },
        texts: ['The settings file can’t be read, so the change can’t be accepted.'],
        buttons: ['Reset settings…'],
    },
    'baseline-unknown': {
        change: { canAccept: false, acceptBlockedReason: 'baseline_unknown', diff: null, addedAllowRules: [] },
        texts: ['Yak can’t show what changed, so it can’t be accepted.'],
        buttons: ['Reset settings…'],
    },
    self: { change: {}, texts: [], buttons: ['Accept change…', 'Reset settings…'] },
};

for (const [name, state] of Object.entries(states)) {
    test(`the ${name} card shows its own words and only the actions that can work, in light, dark and on a phone`, async ({ yak, page }) => {
        await openStopped(yak, page, state.change);

        await expect(page.getByTestId('settings-stopped-line')).toHaveText('Yak is stopped: Claude’s settings changed.');

        for (const text of state.texts) {
            await expect(card(page)).toContainText(text);
        }

        for (const look of ['light', 'dark', 'phone'] as const) {
            await page.emulateMedia({ colorScheme: look === 'dark' ? 'dark' : 'light', reducedMotion: 'reduce' });
            await page.setViewportSize(look === 'phone' ? { width: 390, height: 844 } : { width: 1280, height: 720 });
            await expect(card(page).getByRole('button', { name: /…$/ })).toHaveText(state.buttons);
            expect(await card(page).evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);

            await card(page).scrollIntoViewIfNeeded();
            await shoot(page, `${name}-${look}`);
        }
    });
}
