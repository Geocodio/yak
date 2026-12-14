import { expect, test } from '../support/yak.ts';

test('lets one person compare two pages and pick one', async ({ yak, page }) => {
    await page.setViewportSize({ width: 1400, height: 900 });
    yak.answer('GET', /\/files\/.+/, { body: '<h1>A shared page</h1>', contentType: 'text/html' });
    await yak.open('thread/families/variants');

    await expect(page.getByTestId('variants-head')).toContainText('Which invite page do you like more?');
    await expect(page.getByTestId('variants-row-a')).toContainText('One long page');
    await expect(page.getByTestId('variants-card')).not.toContainText('asked by');
    await expect(page.getByTestId('decision-card')).toHaveCount(0);

    await page.getByTestId('variants-open-b').click();
    await expect(page.getByTestId('variants-view')).toBeVisible();
    await expect(page.getByTestId('variants-pane-a')).toBeVisible();
    await expect(page.getByTestId('variants-pane-b')).toBeVisible();
    await expect(page.getByTestId('variants-prefer-a')).toHaveCount(0);

    await page.getByTestId('variants-view-pick-b').click();
    const sent = await yak.waitForSent('POST', '/threads/thread01/decisions/1/pick');
    expect(sent.body).toMatchObject({ pick: 'b' });

    // The server tells everybody which page was picked.
    const event = structuredClone(yak.answers['/threads/thread01/events'].events[0].data);
    yak.append('decision', { ...event, pick: 'b', pickedBy: event.raisedBy, pickedAt: '2026-03-02T09:31:00+00:00' });
    await expect(page.getByTestId('decision-outcome')).toContainText('Picked B: Three short steps.');
});
