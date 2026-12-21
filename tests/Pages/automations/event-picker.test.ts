import { expect, test } from '../support/yak.ts';

test.describe('the events that start a run', () => {
    test('groups the events by service, finds one by typing, and narrows it by label', async ({ yak, page }) => {
        const saved = await yak.open('automation-board/fortnight', undefined, undefined, (change) => {
            change.props.automation.trigger = 'event';
            change.props.automation.eventTrigger = { kinds: ['pull_request.merged'], batch: 'day', filters: {} };
        });
        yak.answer('PATCH', /^\/automations\/[^/]+$/, () => undefined);

        await page.getByTestId('box-when').click();
        const picker = page.getByTestId('event-picker');
        await expect(picker.getByTestId('event-chips')).toContainText('A pull request is merged');
        await expect(picker.getByTestId('event-group-github').getByRole('checkbox', { name: 'Merged' })).toBeChecked();
        await expect(picker.getByTestId('event-group-linear').getByRole('checkbox')).toHaveCount(0);

        await picker.getByLabel('Search events').fill('linear');
        await expect(picker.getByTestId('event-group-github')).toHaveCount(0);
        await picker.getByRole('checkbox', { name: 'An issue is created' }).click();
        await picker.getByLabel('Search events').fill('');

        await picker.getByRole('button', { name: 'Remove A pull request is merged' }).click();
        await expect(picker.getByTestId('event-filters')).toContainText('Labels');
        await picker.getByTestId('event-group-github').getByRole('button', { name: /GitHub/ }).click();
        await expect(picker.getByTestId('event-group-github')).toContainText('Default branch and CI');
        await picker.getByTestId('event-filters').getByRole('textbox').first().fill('bug, security');
        await page.getByTestId('inspector-save').click();

        const sent = await yak.waitForSent('PATCH', new RegExp(`^/automations/${saved.props.automation.id}$`));
        expect(sent.body).toMatchObject({ event_trigger: { kinds: ['linear.issue_created'], filters: { labels: ['bug', 'security'] } } });
    });
});
