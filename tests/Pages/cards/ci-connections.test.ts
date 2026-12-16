import { expect, test } from '../support/yak.ts';

test.describe('the CI checks card', () => {
    test('shows a failing check that also fails on the default branch, with the diagnosis', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-failed');
        const card = page.getByTestId('card-ci-checks');

        await expect(card).toHaveAttribute('data-state', 'failed');
        await expect(card).toContainText('CI is red, but not because of this change');
        await expect(page.getByTestId('ci-summary')).toHaveText('1 failing · 2 passed · 1 skipped');
        await expect(card).toContainText('Also fails on main');
        await expect(page.getByTestId('ci-diagnosis')).toContainText('two advisories');
        await expect(page.getByTestId('ci-rerun')).toBeVisible();
        await expect(page.getByTestId('card-stop')).toHaveCount(0);
        await expect(page.getByText('tests / tests')).toBeHidden();

        await page.getByTestId('ci-passed-toggle').click();

        await expect(page.getByText('tests / tests')).toBeVisible();
    });

    test('folds the running checks to one row on a short window, opens them, and remembers it after a reload', async ({ yak, page }) => {
        await yak.open('thread/cards/ci-running');
        const toggle = page.getByTestId('ci-checks-toggle');

        await expect(page.getByTestId('card-ci-checks')).toHaveAttribute('data-state', 'running');
        await expect(page.getByTestId('ci-summary')).toContainText('1 of 3 passed · 2 running');
        await expect(toggle).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('#ci-checks-list')).toHaveCount(0);

        await toggle.click();

        await expect(page.getByTestId('ci-check-row')).toHaveCount(2);
        await expect(page.getByTestId('ci-settled-toggle')).toContainText('linter / linter');
        await page.getByTestId('ci-settled-toggle').click();
        await expect(page.getByTestId('ci-check-row')).toHaveCount(3);

        await page.reload();

        await expect(page.getByTestId('ci-checks-toggle')).toHaveAttribute('aria-expanded', 'true');
    });

    test('opens the running checks on a tall window', async ({ yak, page }) => {
        await page.setViewportSize({ width: 1280, height: 1000 });
        await yak.open('thread/cards/ci-running');

        await expect(page.getByTestId('ci-checks-toggle')).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator('#ci-checks-list')).toBeVisible();
    });
});

test.describe('the connection cards', () => {
    test('makes the thread private from the sensitive connection card, and says who must sign in', async ({ yak, page }) => {
        await yak.open('thread/cards/connections');
        const sensitive = page.getByTestId('card-connection-sensitive');

        await expect(sensitive).toContainText('Analytics holds sensitive data');
        await expect(page.getByTestId('card-connection-sign_in')).toContainText('Priya Shah must sign in to Billing');
        await expect(page.getByTestId('connection-sign-in')).toHaveCount(0);

        yak.answer('POST', '/threads/thread01/connection-requests/1', () => {
            yak.props.connectionRequests = yak.props.connectionRequests.filter(({ id }: { id: number }) => id !== 1);
        });
        await page.getByTestId('connection-allow').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/connection-requests/1')).body).toMatchObject({ allow: true });
        await expect(sensitive).toBeHidden();
        await expect(page.getByTestId('card-connection-sign_in')).toBeVisible();
    });

    test('offers an owner who may not use the connection only the answer that works', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[0].canAllow = false;
            connectionRequests[0].whoCanAllow = 'You own this thread, but you may not use Analytics. An admin can add you in Settings, Connections.';
        });
        yak.answer('POST', '/threads/thread01/connection-requests/1', () => {
            yak.props.connectionRequests = yak.props.connectionRequests.slice(1);
        });

        await expect(page.getByTestId('connection-who-can-allow')).toHaveText('You own this thread, but you may not use Analytics. An admin can add you in Settings, Connections.');
        await expect(page.getByTestId('connection-allow')).toHaveCount(0);
        await page.getByTestId('connection-decline').click();

        expect((await yak.waitForSent('POST', '/threads/thread01/connection-requests/1')).body).toMatchObject({ allow: false });
        await expect(page.getByTestId('card-connection-sensitive')).toBeHidden();
    });

    test('shows the person who must sign in a button to do it', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[1].isForViewer = true;
            connectionRequests[1].signInUrl = 'https://auth.example.test/billing';
        });

        await expect(page.getByTestId('card-connection-sign_in')).toContainText('You need to sign in to Billing');
        await expect(page.getByTestId('connection-sign-in')).toHaveText('Sign in to Billing');
    });

    test('asks the person for their GitHub account with the reason and a connect button, and others see the reason alone', async ({ yak, page }) => {
        await yak.open('thread/cards/connections');
        const card = page.getByTestId('card-github-link');

        await expect(card).toContainText('Connect GitHub');
        await expect(card).toContainText('Yak needs your GitHub account to re-run the failed lint job on #412.');
        await expect(page.getByTestId('github-link-connect')).toHaveText('Connect GitHub');
    });

    test('shows another viewer whose account Yak needs and no button', async ({ yak, page }) => {
        await yak.open('thread/cards/connections', ({ connectionRequests }) => {
            connectionRequests[2].isForViewer = false;
            connectionRequests[2].signInUrl = null;
        });

        await expect(page.getByTestId('card-github-link')).toContainText("Yak needs Jane Cooper's GitHub account to re-run the failed lint job on #412.");
        await expect(page.getByTestId('github-link-connect')).toHaveCount(0);
    });
});
