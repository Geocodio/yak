import { expect, test } from '../support/yak.ts';

const openTip = async (page: import('playwright/test').Page) => {
    await page.getByTestId('composer-context').hover();
    await expect(page.getByTestId('composer-context-tip')).toBeVisible();

    return page.getByTestId('composer-context-tip');
};

test.describe('compaction', () => {
    test('marks where someone compacted the conversation, below the earlier messages', async ({ yak, page }) => {
        await yak.open('thread/conversation/compacted');

        const divider = page.getByTestId('compaction-divider');
        await expect(divider).toHaveText('Compacted with /compact · 158k → 22k tokens');
        await expect(page.getByText('The importer is in and the tests pass.')).toBeVisible();
        await expect(page.getByTestId('thread-compacting')).toHaveCount(0);
        await expect(page.getByTestId('composer-context-label')).toHaveText('22k / 1M');
    });

    test('the context popover names the model and shows where it compacts on its own', async ({ yak, page }) => {
        await yak.open('thread/conversation/compacted');

        const tip = await openTip(page);
        await expect(tip).toContainText('ModelOpus 5.5');
        const auto = tip.getByTestId('composer-auto-compact');
        await expect(auto).toContainText('Compacts at967,000 (97%)');
        await expect(auto).toContainText('Left945,457');
        await expect(auto).toContainText('Compact now/compact');
        await expect(tip.getByTestId('composer-auto-compact-marker')).toHaveAttribute('style', /left: calc\(97% - 1px\)/);
        await expect(page.getByTestId('composer-context')).not.toHaveClass(/text-warn/);
    });

    test('close to the threshold the ring and what is left turn amber', async ({ yak, page }) => {
        await yak.open('thread/conversation/compacted', (props) => {
            props.composer.context = { tokens: 900_000, input: 280, cacheRead: 896_620, cacheCreation: 3_100 };
        });

        await expect(page.getByTestId('composer-context')).toHaveClass(/text-warn/);
        const tip = await openTip(page);
        await expect(tip.getByTestId('composer-auto-compact')).toContainText('Left67,000');
        await expect(tip.getByText('67,000', { exact: true })).toHaveClass(/text-warn/);
    });

    test('says when auto-compact is off', async ({ yak, page }) => {
        await yak.open('thread/conversation/compacted', (props) => {
            props.composer.autoCompact = { threshold: null, enabled: false, model: 'claude-opus-5-5' };
        });

        const auto = (await openTip(page)).getByTestId('composer-auto-compact');
        await expect(auto).toContainText('Compacts atOff');
        await expect(auto.getByTestId('composer-auto-compact-marker')).toHaveCount(0);
    });

    test('shows the compaction while it runs, then its marker', async ({ yak, page }) => {
        await yak.open('thread/conversation/streaming');
        await expect.poll(() => yak.live.hasSubscriber('private-thread.thread01')).toBe(true);

        yak.append('entry', { role: 'system', subtype: 'compacting' });
        await expect(page.getByTestId('thread-compacting')).toContainText('Compacting conversation…');

        yak.append('entry', { role: 'system', subtype: 'compact_boundary', trigger: 'auto', preTokens: 167_000, postTokens: 31_000, durationMs: 20_000 });
        await expect(page.getByTestId('compaction-divider')).toHaveText('Compacted automatically · 167k → 31k tokens');
        await expect(page.getByTestId('thread-compacting')).toHaveCount(0);
    });
});
