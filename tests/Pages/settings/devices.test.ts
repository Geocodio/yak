import { expect, test } from '../support/yak.ts';
import { flash } from './helpers.ts';

type Device = { id: number; name: string; kind: string };

test.describe('the devices of a person', () => {
    test('revokes a computer that owns a thread, after saying what happens to the thread', async ({ yak, page }) => {
        await yak.open('settings/devices', (props) => {
            props.devices = props.devices.filter((device: Device) => device.name === 'work-mac');
        });
        const device = yak.props.devices[0] as Device;
        yak.answer('DELETE', `/settings/devices/${device.id}`, () => {
            yak.props.devices = [];
        });

        await expect(page.getByTestId('device-row')).toHaveCount(1);
        await expect(page.getByTestId('device-row')).toContainText('Fix the billing export');
        await page.getByTestId('device-revoke').click();
        await expect(page.getByRole('alertdialog')).toContainText('returns to Yak as it was when it left');
        await page.getByTestId('device-revoke-confirm').click();

        await yak.waitForSent('DELETE', `/settings/devices/${device.id}`);
        await expect(page.getByTestId('device-revoked-banner')).toContainText('Revoked work-mac. Its token stopped working right away.');
        await expect(page.getByTestId('no-devices')).toBeVisible();
    });

    test('says before a revoke that a thread returns, also one that the person cannot open', async ({ yak, page }) => {
        await yak.open('settings/devices', (props) => {
            props.devices = props.devices.filter((device: Device) => device.name === 'work-mac').map((device: Device) => ({ ...device, owned_threads: [], hidden_thread_count: 1 }));
        });

        await page.getByTestId('device-revoke').click();

        await expect(page.getByRole('alertdialog')).toContainText('This computer has a thread that you can no longer open right now. It returns to Yak as it was when it left.');
    });

    test('lists computers and a phone, and hints only at a computer that is not used', async ({ yak, page }) => {
        await yak.open('settings/devices');

        await expect(page.getByTestId('device-row')).toHaveCount(3);
        await expect(page.getByTestId('add-computer')).toBeVisible();
        await expect(page.getByText('/install | sh')).toBeVisible();
        await expect(page.getByTestId('device-stale-hint')).toHaveCount(1);
        await expect(page.getByTestId('device-row').filter({ hasText: 'old-mac' }).getByTestId('device-stale-hint')).toHaveText('Not used in 91 days. Revoke it if this computer is gone.');
        await expect(page.getByTestId('device-row').filter({ hasText: 'A phone with a long name' }).getByTestId('device-stale-hint')).toHaveCount(0);
        await expect(page.getByTestId('device-row').filter({ hasText: 'A phone with a long name' })).not.toContainText('Never teleported');
        await expect(page.getByTestId('device-row').filter({ hasText: 'old-mac' })).toContainText('Never teleported');
    });

    test('lists a Mac with its model, system and app, and says how to use it again after a revoke', async ({ yak, page }) => {
        await yak.open('settings/devices-mac');
        const device = yak.props.devices[0] as Device;
        yak.answer('DELETE', `/settings/devices/${device.id}`, () => {
            yak.props.devices = [];
        });

        await expect(page.getByTestId('device-row')).toContainText('Mac16,1 \u00b7 macOS 27.2 \u00b7 Yak app 1.0.0');
        await page.getByTestId('device-revoke').click();
        await expect(page.getByRole('alertdialog')).toContainText('This Mac can no longer use Yak.');
        await page.getByTestId('device-revoke-confirm').click();

        await expect(page.getByTestId('device-revoked-banner')).toContainText('Revoked Test Mac. Its token stopped working right away. To use that Mac again, sign in from the Yak app.');
    });

    test('offers the Mac download under the add-a-computer card, and hides it without a URL', async ({ yak, page }) => {
        await yak.open('settings/devices', (props) => {
            props.macDownloadUrl = 'https://downloads.example.test/Yak.dmg';
        });

        const card = page.getByTestId('mac-download');
        await expect(card).toContainText('Yak for Mac');
        await expect(card).toContainText('macOS 15 or later \u00b7 Apple silicon');
        await expect(card.getByRole('link', { name: 'Download' })).toHaveAttribute('href', 'https://downloads.example.test/Yak.dmg');
        await expect(card.getByRole('link', { name: 'Download' })).toHaveAttribute('download', '');

        await yak.open('settings/devices', (props) => {
            props.macDownloadUrl = null;
        });
        await expect(page.getByTestId('add-computer')).toBeVisible();
        await expect(page.getByTestId('mac-download')).toHaveCount(0);
    });

    test('shows a person without devices the install command and that it waits for the computer', async ({ yak, page }) => {
        await yak.open('settings/devices-empty');

        await expect(page.getByText('No devices paired')).toBeVisible();
        await expect(page.getByTestId('teleport-install-command')).toContainText('/install | sh');
        await expect(page.getByTestId('teleport-waiting')).toContainText('Waiting for your computer');
    });

    test('offers the Mac download to a person without devices, unless the URL is missing or the session is the Mac app', async ({ yak, page }) => {
        await yak.open('settings/devices-empty', (props) => {
            props.macDownloadUrl = 'https://downloads.example.test/Yak.dmg';
        });
        await expect(page.getByTestId('mac-download').getByRole('link', { name: 'Download' })).toHaveAttribute('href', 'https://downloads.example.test/Yak.dmg');

        await yak.open('settings/devices-empty', (props) => {
            props.macDownloadUrl = null;
        });
        await expect(page.getByTestId('no-devices')).toBeVisible();
        await expect(page.getByTestId('mac-download')).toHaveCount(0);

        await yak.open('settings/devices-empty', (props) => {
            props.macDownloadUrl = 'https://downloads.example.test/Yak.dmg';
            props.isDesktopSession = true;
        });
        await expect(page.getByTestId('mac-download')).toHaveCount(0);
    });
});

test.describe('the page that approves a device', () => {
    test('shows the code of a computer and sends it when the person approves', async ({ yak, page }) => {
        const saved = await yak.open('settings/device-approve');
        yak.answer('POST', '/device/approve', () => {
            flash(yak, { success: 'Approved.' });
        });

        await expect(page.getByTestId('device-code')).toHaveText(saved.props.code);
        await expect(page.getByText('Only approve a code you just saw in your own terminal.')).toBeVisible();
        await expect(page.getByRole('link', { name: 'About device sign-in' })).toBeVisible();
        await expect(page.locator('#device-name')).toHaveCount(0);
        await page.getByTestId('device-approve').click();

        expect((await yak.waitForSent('POST', '/device/approve')).body).toEqual({ code: saved.props.code });
    });

    test('names a phone and leaves out its hardware identifier', async ({ yak, page }) => {
        await yak.open('settings/device-approve-phone');

        await expect(page.getByTestId('device-state')).toHaveText('Connect Test phone to Yak?');
        await expect(page.getByTestId('device-state')).not.toContainText('iPhone19,4');
        await expect(page.getByTestId('device-approve')).toHaveText('Approve this phone');
        await expect(page.getByText('Approving gives this phone the same access to Yak as you have in this browser.')).toBeVisible();
    });

    test('points a phone at the Yak app when the code was turned down or expired', async ({ yak, page }) => {
        for (const state of ['denied', 'expired']) {
            await yak.open('settings/device-approve-phone', (props) => {
                props.state = state;
            });
            await expect(page).toHaveTitle(/Connect a phone/);
            await expect(page.getByText('Only approve a code you just saw in the Yak app.')).toBeVisible();
            await expect(page.locator('body')).not.toContainText(/yak login|terminal/i);
            await expect(page.getByRole('button', { name: /Enter a/ })).toHaveCount(0);
        }
    });

    test.describe('a Mac', () => {
        test('names the Mac, its system, model and app, and says nothing of a terminal', async ({ yak, page }) => {
            await yak.open('settings/device-approve-mac');

            await expect(page).toHaveTitle(/Connect a Mac/);
            await expect(page.getByTestId('device-state')).toHaveText('Connect Test Mac to Yak?');
            await expect(page.getByText('Check that this code is the one in the Yak app.')).toBeVisible();
            await expect(page.getByText('Approving gives this Mac the same access to Yak as you have in this browser. You can revoke it any time in Settings, Devices.')).toBeVisible();
            await expect(page.getByText('Reported by the Mac, so it is only a hint. The code is what proves it is yours.')).toBeVisible();
            await expect(page.locator('dl')).toContainText('macOS 27.2');
            await expect(page.locator('dl')).toContainText('Mac16,1');
            await expect(page.locator('dl')).toContainText('Yak 1.0.0');
            await expect(page.getByText('Only approve a code you just saw in the Yak app.')).toBeVisible();
            await expect(page.getByRole('link', { name: 'About device sign-in' })).toHaveCount(0);
            await expect(page.getByTestId('device-approve')).toHaveText('Approve this Mac');
            await expect(page.locator('body')).not.toContainText(/teleport|yak login|terminal/i);
        });

        test('says that the Mac is connected after the approval', async ({ yak, page }) => {
            await yak.open('settings/device-approve-mac', (props) => {
                props.state = 'approved';
            });

            await expect(page.getByTestId('device-state')).toHaveText('Mac connected');
            await expect(page.getByText('Go back to the Yak app. It finishes by itself, and you can close this tab.')).toBeVisible();
            await expect(page.getByRole('link', { name: 'See your devices' })).toBeVisible();
            await expect(page.locator('body')).not.toContainText(/teleport|yak login|terminal|What to try first/i);
        });

        test('points at the Yak app when the code was turned down or expired', async ({ yak, page }) => {
            await yak.open('settings/device-approve-mac', (props) => {
                props.state = 'denied';
            });
            await expect(page.getByText('If you did not start signing in from the Yak app, someone may have typed your code by guessing.')).toBeVisible();
            await expect(page.locator('body')).not.toContainText(/yak login|terminal/i);
            await expect(page.getByRole('button', { name: /Enter a/ })).toHaveCount(0);

            await yak.open('settings/device-approve-mac', (props) => {
                props.state = 'expired';
            });
            await expect(page.getByText('Codes work for 10 minutes. Start signing in again in the Yak app and use the new code.')).toBeVisible();
            await expect(page.locator('body')).not.toContainText(/yak login|terminal/i);
            await expect(page.getByRole('button', { name: /Enter a/ })).toHaveCount(0);
        });
    });

    test('says that an unknown code matches no computer', async ({ yak, page }) => {
        await yak.open('settings/device-approve-unknown');

        await expect(page.getByText('does not match a waiting computer')).toBeVisible();
    });
    test.describe('adding a phone', () => {
        const waitingCode = { id: 7, qrPayload: 'yak://pair?code=abc', qrSvg: '<svg viewBox="0 0 1 1"></svg>', expiresAt: '2026-03-02T09:32:00+00:00', expiresInSeconds: 120 };

        test('shows a code only after a click and names the phone once it pairs', async ({ yak, page }) => {
            await yak.open('settings/devices', (props) => {
                props.devices = props.devices.filter((device: Device) => device.kind !== 'phone');
            });
            const phone = { ...yak.props.devices[0], id: 9, name: 'Test phone', kind: 'phone', model: 'iPhone19,4', os: '27.2.1', app_version: '1.0.0', cli_version: null, arch: null };
            let state = 'waiting';
            yak.answer('POST', '/settings/devices/pairing-codes', { status: 201, json: waitingCode });
            yak.answer('GET', '/settings/devices/pairing-codes/7', () => ({ json: { state, device: state === 'paired' ? phone : null } }));

            await expect(page.getByTestId('pairing-qr')).toHaveCount(0);
            await page.getByTestId('add-phone').click();
            await expect(page.getByTestId('pairing-qr')).toBeVisible();
            await expect(page.getByText('The code works once')).toBeVisible();
            await expect(page.getByText('Open the Yak app on your phone or iPad and scan this code.')).toBeVisible();
            await expect(page.getByTestId('pairing-qr')).toHaveAttribute('data-qr-payload', waitingCode.qrPayload);

            state = 'paired';
            yak.props.devices = [...yak.props.devices, phone];
            await page.clock.fastForward(2500);

            await expect(page.getByTestId('phone-paired-banner')).toContainText('Test phone is paired.');
            await expect(page.getByTestId('pairing-qr')).toHaveCount(0);
            await expect(page.getByTestId('device-row').filter({ hasText: 'Test phone' })).toContainText('iPhone19,4 \u00b7 27.2.1');
            await expect(page.getByTestId('device-row').filter({ hasText: 'Test phone' })).not.toContainText('iOS 27.2.1');
        });

        test('offers a new code once the first one has expired', async ({ yak, page }) => {
            await yak.open('settings/devices');
            let created = 0;
            yak.answer('POST', '/settings/devices/pairing-codes', () => ({ status: 201, json: { ...waitingCode, id: 7 + created++ } }));
            yak.answer('GET', /\/settings\/devices\/pairing-codes\/7$/, { json: { state: 'expired', device: null } });

            await page.getByTestId('add-phone').click();
            await expect(page.getByTestId('pairing-qr')).toBeVisible();
            await page.clock.fastForward(2500);
            await expect(page.getByTestId('pairing-expired')).toBeVisible();

            await page.getByRole('button', { name: 'Show a new code' }).click();
            await expect(page.getByTestId('pairing-qr')).toBeVisible();
            expect(created).toBe(2);
        });

        test('recovers from a failed code request with a retry in place', async ({ yak, page }) => {
            await yak.open('settings/devices');
            let isFailing = true;
            yak.answer('POST', '/settings/devices/pairing-codes', () => (isFailing ? { status: 500, json: { message: 'Server Error' } } : { status: 201, json: waitingCode }));

            await page.getByTestId('add-phone').click();
            await expect(page.getByTestId('pairing-failed')).toBeVisible();

            isFailing = false;
            await page.getByRole('button', { name: 'Try again' }).click();
            await expect(page.getByTestId('pairing-qr')).toBeVisible();
        });
    });
});

test.describe('a session that came from the Mac app', () => {
    const notice = 'Use your browser for this. The Yak app cannot add devices, keys or accounts.';

    test('shows the notice in place of the Approve button and keeps the deny button', async ({ yak, page }) => {
        await yak.open('settings/device-approve-mac', (props) => {
            props.isDesktopSession = true;
        });

        await expect(page.getByTestId('device-desktop-notice')).toHaveText(notice);
        await expect(page.getByTestId('device-approve')).toHaveCount(0);
        await expect(page.getByTestId('device-deny')).toBeVisible();
    });

    test('shows the notice on the devices page in place of the add controls', async ({ yak, page }) => {
        await yak.open('settings/devices', (props) => {
            props.isDesktopSession = true;
            props.macDownloadUrl = 'https://downloads.example.test/Yak.dmg';
        });

        await expect(page.getByTestId('desktop-notice')).toHaveText(notice);
        await expect(page.getByTestId('add-phone')).toHaveCount(0);
        await expect(page.getByTestId('add-computer')).toHaveCount(0);
        await expect(page.getByTestId('mac-download')).toHaveCount(0);
        await expect(page.getByTestId('device-row')).toHaveCount(3);
    });

    test('shows the notice on the SSH keys page in place of the add button', async ({ yak, page }) => {
        await yak.open('settings/ssh-keys', (props) => {
            props.isDesktopSession = true;
        });

        await expect(page.getByTestId('desktop-notice')).toHaveText(notice);
        await expect(page.getByTestId('ssh-add-key')).toHaveCount(0);
    });

    test('keeps every add control in a browser session', async ({ yak, page }) => {
        await yak.open('settings/devices');
        await expect(page.getByTestId('add-phone')).toBeVisible();
        await expect(page.getByTestId('desktop-notice')).toHaveCount(0);

        await yak.open('settings/ssh-keys');
        await expect(page.getByTestId('ssh-add-key')).toBeVisible();
    });
});
