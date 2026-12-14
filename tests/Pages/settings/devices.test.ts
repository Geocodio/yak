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

    test('shows a person without devices the install command and that it waits for the computer', async ({ yak, page }) => {
        await yak.open('settings/devices-empty');

        await expect(page.getByText('No devices paired')).toBeVisible();
        await expect(page.getByTestId('teleport-install-command')).toContainText('/install | sh');
        await expect(page.getByTestId('teleport-waiting')).toContainText('Waiting for your computer');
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
