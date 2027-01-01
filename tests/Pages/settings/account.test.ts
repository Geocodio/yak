import { expect, test } from '../support/yak.ts';
import { flash } from './helpers.ts';

test.describe('the profile', () => {
    test('shows the flash that arrives with a full page load, as after connecting GitHub', async ({ yak, page }) => {
        await yak.open('settings/profile', (props) => {
            props.flash = { ...props.flash, success: 'GitHub connected as jane-cooper.', id: 'github-connected' };
        });

        await expect(page.getByLabel('Notifications').getByText('GitHub connected as jane-cooper.')).toBeVisible();
    });

    test('shows the connected GitHub account', async ({ yak, page }) => {
        await yak.open('settings/profile');

        const card = page.getByTestId('github-account-card');
        await expect(card.getByText('GitHub', { exact: true })).toBeVisible();
        await expect(card.getByText('jane-cooper')).toBeVisible();
        await expect(card.getByText('Connected', { exact: true })).toBeVisible();
        await expect(card.getByText(/^Linked \d/)).toBeVisible();
        await expect(card.getByRole('button', { name: 'Disconnect' })).toBeVisible();
        await expect(card.getByRole('button', { name: 'Reconnect' })).toHaveCount(0);
    });

    test('asks a person who linked GitHub before pull requests opened as them to reconnect', async ({ yak, page }) => {
        await yak.open('settings/profile', (props) => {
            props.profile.github!.opensPullRequestsAsYou = false;
        });

        const card = page.getByTestId('github-account-card');
        await expect(card.getByText('Reconnect needed')).toBeVisible();
        await expect(card.getByText('Connected', { exact: true })).toHaveCount(0);
        await expect(card.getByRole('button', { name: 'Reconnect' })).toBeVisible();
        await expect(card.getByRole('button', { name: 'Disconnect' })).toBeVisible();
    });

    test('offers to connect GitHub when no account is linked', async ({ yak, page }) => {
        await yak.open('settings/profile-new');

        await expect(page.getByTestId('github-account-card').getByRole('button', { name: 'Connect GitHub' })).toBeVisible();
        await expect(page.getByText('Connect to open pull requests under your name.')).toBeVisible();
        await expect(page.getByText('Connected', { exact: true })).toHaveCount(0);
    });

    test('lists the sender addresses and adds a new one', async ({ yak, page }) => {
        await yak.open('settings/profile');
        yak.answer('POST', '/settings/profile/email-addresses', (sent) => {
            yak.props.profile.emailToYak.addresses.push({ id: 9, email: sent.body.email, confirmed: false });
            flash(yak, { success: `Confirmation sent to ${sent.body.email}.` });
        });

        const card = page.getByTestId('email-to-yak-card');
        await expect(card).toContainText('yak@yak.example.test');
        await expect(card).toContainText('Sign-in address');
        await expect(card).toContainText('Confirmed');
        await page.getByTestId('add-email-address').fill('jane@new.example.com');
        await page.getByRole('button', { name: 'Add address' }).click();

        expect((await yak.waitForSent('POST', '/settings/profile/email-addresses')).body).toEqual({ email: 'jane@new.example.com' });
        await expect(page.getByLabel('Notifications').getByText('Confirmation sent to jane@new.example.com.')).toBeVisible();
        await expect(card).toContainText('Waiting for confirmation');
        await expect(card).toContainText('jane@new.example.com');
    });

    test('says that something went wrong when adding an address fails on the server', async ({ yak, page }) => {
        await yak.open('settings/profile');
        yak.answer('POST', '/settings/profile/email-addresses', { status: 500, json: { message: 'Server Error' } });

        await page.getByTestId('add-email-address').fill('jane@new.example.com');
        await page.getByRole('button', { name: 'Add address' }).click();

        await expect(page.getByLabel('Notifications').getByText('Something went wrong on the server.')).toBeVisible();
    });
});

test.describe('the settings of a member', () => {
    test('has no People item in the menu', async ({ yak, page }) => {
        await yak.open('settings/ssh-keys', (props) => {
            props.auth.user.isAdmin = false;
        });

        await expect(page.getByRole('link', { name: 'SSH keys' }).first()).toBeVisible();
        await expect(page.getByRole('link', { name: 'People' })).toHaveCount(0);
    });

    test('shows the empty SSH keys and the one-field dialog with the error of the server', async ({ yak, page }) => {
        await yak.open('settings/ssh-keys');
        yak.answer('POST', '/settings/ssh-keys', () => {
            yak.props.errors = { public_key: 'Yak could not read this as a public key.' };
        });

        await expect(page.getByText('The keys that can open a shell in the sandboxes of threads you drive.')).toBeVisible();
        await expect(page.getByText('Set up your computer')).toBeVisible();
        await expect(page.getByText('No extra keys.')).toBeVisible();
        await page.getByTestId('ssh-add-key').click();
        await expect(page.getByTestId('ssh-key-public')).toBeVisible();
        await expect(page.getByTestId('ssh-key-name')).toHaveCount(0);
        await page.getByTestId('ssh-key-public').fill('not a key');
        await page.getByTestId('ssh-add-submit').click();

        expect((await yak.waitForSent('POST', '/settings/ssh-keys')).body).toMatchObject({ public_key: 'not a key' });
        await expect(page.getByText('Yak could not read this as a public key.')).toBeVisible();
    });
});

test.describe('the people of an admin', () => {
    test('changes the role of another person and shows the toast', async ({ yak, page }) => {
        await yak.open('settings/people');
        const bo = yak.props.people.find((person: { name: string }) => person.name === 'Priya Shah');
        yak.answer('PATCH', `/settings/people/${bo.id}`, () => {
            bo.role = 'admin';
            flash(yak, { success: 'Made Priya Shah an admin.' });
        });

        await expect(page.getByTestId('person-row')).toHaveCount(3);
        await page.getByLabel('Role for Priya Shah').click();
        await page.getByRole('option', { name: 'Admin' }).click();

        expect((await yak.waitForSent('PATCH', `/settings/people/${bo.id}`)).body).toEqual({ role: 'admin' });
        await expect(page.getByLabel('Notifications').getByText('Made Priya Shah an admin.')).toBeVisible();
    });
});

test.describe('the notifications', () => {
    test('sends a toggle and offers to install the app when the browser allows it', async ({ yak, page }) => {
        await yak.open('settings/notifications');
        yak.answer('PUT', '/settings/notifications', { json: {} });

        await expect(page.getByText('Push is not set up on this server')).toBeVisible();
        await expect(page.getByText('Turn finished')).toBeVisible();
        const toggle = page.getByTestId('event-toggle-turn_finished');
        await expect(toggle).toHaveAttribute('aria-checked', 'true');
        await toggle.click();
        expect((await yak.waitForSent('PUT', '/settings/notifications')).body).toMatchObject({ turn_finished: false });
        await expect(toggle).toHaveAttribute('aria-checked', 'false');

        await expect(page.getByTestId('install-button')).toHaveCount(0);
        await page.evaluate(() => window.dispatchEvent(new Event('beforeinstallprompt')));
        await expect(page.getByTestId('install-button')).toBeVisible();
    });

    test('sends how many quiet days make a thread collect dust', async ({ yak, page }) => {
        await yak.open('settings/notifications', (props) => Object.assign(props, { dustAfterDays: 7 }));
        yak.answer('PUT', '/settings/notifications', { json: {} });

        await expect(page.getByTestId('dust-after-days')).toHaveText(/7 days/);
        await page.getByTestId('dust-after-days').click();
        await page.getByRole('option', { name: '14 days' }).click();

        expect((await yak.waitForSent('PUT', '/settings/notifications')).body).toEqual({ dust_after_days: 14 });
        await expect(page.getByTestId('dust-after-days')).toHaveText(/14 days/);
    });
});

test.describe('the limits of an admin', () => {
    test('shows the message of a rejected value once, also when deferred data arrives after it', async ({ yak, page }) => {
        let suggestion: unknown;
        let release: () => void = () => {};
        const arrives = new Promise<void>((resolve) => (release = resolve));
        await yak.open(
            'settings/limits',
            (props) => {
                suggestion = props.suggestion;
                delete props.suggestion;
            },
            undefined,
            (saved) => {
                saved.deferredProps = { default: ['suggestion'] };
            },
        );
        // The first answer is the page itself; the next one is the deferred reload, and it waits for the form.
        let answered = 0;
        yak.answer('GET', '/settings/limits', async () => {
            if (++answered > 1) {
                await arrives;
                yak.props.suggestion = suggestion;
            }
        });
        yak.answer('PUT', '/settings/limits', () => {
            yak.props.errors = { 'values.awake_cap': 'The awake cap must be at least 1.' };
        });

        await page.getByTestId('limit-awake_cap').locator('input').fill('0');
        await page.getByTestId('limits-save').click();
        await yak.waitForSent('PUT', '/settings/limits');
        await expect(page.getByText('must be at least 1')).toHaveCount(1);

        release();
        await expect.poll(() => yak.sentTo('GET', '/settings/limits').length).toBeGreaterThan(1);
        await expect(page.getByTestId('limits-group-sandboxes')).toContainText('Awake sandboxes on this server');
        await expect(page.getByText('must be at least 1')).toHaveCount(1);
        await expect(page.getByLabel('Notifications').getByText('must be at least 1')).toHaveCount(0);
    });
});

test.describe('the capacity suggestion', () => {
    test('stays away after Not now, also after a reload, and comes back after seven days', async ({ yak, page }) => {
        await yak.open('settings/limits', (props) => {
            props.suggestion = { ...props.suggestion, state: 'up', suggested: 12, samplesAtLimit: 40, totalSamples: 2000, memoryPeak: 0.4, cpuPeak: 0.3, memoryUsedGbAtPeak: 26 };
        });
        await expect(page.getByTestId('capacity-suggestion')).toBeVisible();
        await expect(page.getByTestId('capacity-apply')).toContainText('Raise the limit to 12');

        await page.getByRole('button', { name: 'Not now' }).click();
        await expect(page.getByTestId('capacity-suggestion')).toHaveCount(0);
        await page.reload();

        await expect(page.getByTestId('limits-group-sandboxes')).toBeVisible();
        await expect(page.getByTestId('capacity-suggestion')).toHaveCount(0);

        await page.clock.fastForward(8 * 86_400_000);
        await page.reload();

        await expect(page.getByTestId('capacity-suggestion')).toBeVisible();
    });
});

test.describe('a profile opened from the Mac app', () => {
    const notice = 'Use your browser for this. The Yak app cannot add devices, keys or accounts.';

    test('shows the notice in place of the add and connect controls and keeps removing', async ({ yak, page }) => {
        await yak.open('settings/profile', (props) => {
            props.isDesktopSession = true;
        });

        await expect(page.getByTestId('email-to-yak-card').getByTestId('desktop-notice')).toHaveText(notice);
        await expect(page.getByTestId('add-email-address')).toHaveCount(0);
        await expect(page.getByTestId('github-account-card').getByTestId('desktop-notice')).toHaveCount(0);
        await expect(page.getByRole('button', { name: 'Disconnect' })).toBeVisible();
        await expect(page.getByRole('button', { name: 'Remove' }).first()).toBeVisible();
        await expect(page.getByRole('button', { name: 'Resend' })).toHaveCount(0);
        await expect(page.getByLabel('Email', { exact: true })).toHaveAttribute('readonly', '');

        await yak.open('settings/profile-new', (props) => {
            props.isDesktopSession = true;
        });
        await expect(page.getByTestId('github-account-card').getByRole('button', { name: 'Connect GitHub' })).toHaveCount(0);
        await expect(page.getByTestId('github-account-card').getByTestId('desktop-notice')).toHaveText(notice);
    });
});

test.describe('thread cards and notifications opened from the Mac app', () => {
    const notice = 'Use your browser for this. The Yak app cannot add devices, keys or accounts.';

    test('shows the notice in place of the turn on button', async ({ yak, page }) => {
        await page.addInitScript(() => {
            Object.defineProperty(Notification, 'permission', { get: () => 'default' });
            Object.assign(window, { PushManager: window.PushManager ?? class {} });
            Object.defineProperty(navigator, 'serviceWorker', { value: { ready: new Promise(() => {}) }, configurable: true });
        });
        await yak.open('settings/notifications', (props) => {
            props.isDesktopSession = true;
            props.vapidPublicKey = 'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U';
            props.devices = [];
        });

        await expect(page.getByTestId('enable-push')).toHaveCount(0);
        await expect(page.getByTestId('desktop-notice')).toContainText(notice);
    });
});

test('the capacity suggestion says that it is about the main server when other servers take threads', async ({ yak, page }) => {
    await yak.open('settings/limits', (props) => {
        props.suggestion = { ...props.suggestion, state: 'fits', servers: 2 };
    });

    await expect(page.getByTestId('capacity-suggestion')).toContainText('The limit fits the main server');
    await expect(page.getByTestId('capacity-suggestion')).toContainText('the main server used at most');
});
