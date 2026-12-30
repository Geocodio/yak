import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { expect, test } from '../support/yak.ts';

const script = readFileSync(join(import.meta.dirname, '../../../public/yak-notes.js'), 'utf8');

/** The page is the top window here, so what the script sends to its parent arrives at the page itself. */
const app = `<!DOCTYPE html><html><head><script>window.got = []; addEventListener('message', (event) => got.push(event.data));</script><script>${script}</script></head>
<body><button onclick="document.querySelector('form').hidden = false">Edit</button><form hidden><input name="name"></form><div style="height:2000px"></div><p>Remind me the evening before</p></body></html>`;

test('the script in the app takes the steps of a review case and says what the page does not have', async ({ yak, page }) => {
    yak.answer('GET', '/plants/7', { contentType: 'text/html', body: app });
    await page.goto('/plants/7');
    const answerTo = (id: number) => page.evaluate((wanted) => (window as unknown as { got: { type: string; id?: number; error?: string | null }[] }).got.find((message) => message.type === 'yak.notes.case' && message.id === wanted && message.error !== undefined) ?? null, id);
    const ask = async (question: { id: number; step?: Record<string, string>; expect?: string[] }) => {
        await page.evaluate((data) => window.postMessage({ type: 'yak.notes.case', ...data }, '*'), question);
        await expect.poll(() => answerTo(question.id), { timeout: 12_000 }).not.toBeNull();

        return (await answerTo(question.id))?.error;
    };

    expect(await ask({ id: 0, step: { do: 'click', text: 'edit' } })).toBeNull();
    expect(await ask({ id: 1, step: { do: 'type', selector: 'input[name=name]', value: 'Fern' } })).toBeNull();
    await expect(page.locator('input')).toHaveValue('Fern');
    expect(await ask({ id: 2, expect: ['the evening before'] })).toBeNull();
    await expect(page.getByText('Remind me')).toBeInViewport();
    expect(await ask({ id: 3, step: { do: 'click', selector: '#gone' } })).toBe('The page does not have #gone.');
});
