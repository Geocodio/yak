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

    // Both pages open the same view, so the picker offers them as one entry and the switch names them.
    await page.getByTestId('preview-target-picker').click();
    await expect(page.getByTestId('preview-target-menu').getByText('Compare 2 designs')).toHaveCount(1);
    await expect(page.locator('[data-testid^="preview-target-file:"]')).toHaveCount(1);
    await page.keyboard.press('Escape');
    await page.getByTestId('variants-segment-b').click();
    await expect(page.getByTestId('variants-segment-b')).toContainText('Three short steps');
    await expect(page.getByTestId('variants-pane-a')).toHaveCount(0);

    await page.getByTestId('variants-view-pick-b').click();
    const sent = await yak.waitForSent('POST', '/threads/thread01/decisions/1/pick');
    expect(sent.body).toMatchObject({ pick: 'b' });

    // The server tells everybody which page was picked.
    const event = structuredClone(yak.answers['/threads/thread01/events'].events[0].data);
    yak.append('decision', { ...event, pick: 'b', state: 'settled', pickedBy: event.raisedBy, pickedAt: '2026-03-02T09:31:00+00:00' });
    await expect(page.getByTestId('decision-outcome')).toContainText('Picked B: Three short steps.');

    // After the pick the files are listed on their own again.
    await page.getByTestId('preview-target-picker').click();
    await expect(page.locator('[data-testid^="preview-target-file:"]')).toHaveCount(2);
});
