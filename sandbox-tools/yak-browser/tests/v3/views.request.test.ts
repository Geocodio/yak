import { test } from 'node:test';
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { requestViewHtml } from '../../src/v3/views/request.ts';
import { DEFAULT_THEME } from '../../src/v3/views/frame.ts';
import { readWalkthroughData, type ExportedRequest } from '../../src/v3/walkthroughData.ts';

const [request] = JSON.parse(readFileSync(new URL('../fixtures/walkthrough/requests.json', import.meta.url), 'utf8')) as ExportedRequest[];
const theme = DEFAULT_THEME;
const count = (html: string, needle: string) => html.split(needle).length - 1;

test('compare shows both columns, status lines, headers and the footer', () => {
  const html = requestViewHtml(request, { compare: true, theme });
  assert.ok(html.includes('data-testid="compare"') && html.includes('data-testid="after"'));
  assert.ok(html.includes('63d5b20') && html.includes('default branch abacc68'));
  assert.strictEqual(count(html, '403 Forbidden'), 2);
  assert.ok(html.includes('content-type: application/json'));
  assert.ok(html.includes('Same request sent to both versions of the code. Highlighted lines differ from the old response. Responses are unedited; long result lists are folded.'));
  assert.ok(html.includes('GET') && html.includes('/v1/orders?status=open') && !html.includes('debug=1'));
});

test('compare marks changed body and header lines only in the new column', () => {
  const html = requestViewHtml(request, { compare: true, theme });
  const after = html.slice(html.indexOf('data-testid="after"'));
  assert.ok(/data-testid="changed">\s*<span class="k">&quot;resets_at&quot;/.test(after));
  assert.ok(/data-testid="changed"[^>]*>X-RateLimit-Remaining: 0</.test(after));
  assert.ok(!/data-testid="changed">\s*<span class="k">&quot;reference&quot;/.test(after));
  assert.ok(!/data-testid="changed"[^>]*>\}</.test(after));
  assert.ok(!html.slice(0, html.indexOf('data-testid="after"')).includes('data-testid="changed"'));
  assert.ok(after.includes('[ 2 results, folded ]'));
});

test('a cut body shows the note and raw unhighlighted text', () => {
  const r = structuredClone(request);
  r.newest.isBodyCut = true;
  r.newest.body = '{"a": 1';
  const html = requestViewHtml(r, { compare: false, theme });
  assert.ok(html.includes('Body cut at 1,024 KB'));
  assert.ok(html.includes('<pre>{&quot;a&quot;: 1</pre>'));
});

test('a body that is not text shows its type and size', () => {
  const r = structuredClone(request);
  Object.assign(r.newest, { contentType: 'image/png', body: null, bodyBytes: 12345 });
  assert.ok(requestViewHtml(r, { compare: false, theme }).includes('Not text: image/png, 12,345 bytes'));
});

test('without compare there is one column and shownPaths lines are marked', () => {
  const html = requestViewHtml(request, { compare: false, theme });
  assert.ok(!html.includes('data-testid="compare"') && !html.includes('data-testid="before"'));
  assert.strictEqual(count(html, 'class="col"'), 1);
  assert.ok(/data-testid="changed">\s*<span class="k">&quot;code&quot;/.test(html));
  assert.ok(!/data-testid="changed">\s*<span class="k">&quot;count&quot;/.test(html));
});

test('status text: unknown code shows the number, a failed request shows its state; body is escaped', () => {
  const r = structuredClone(request);
  r.newest.status = 418;
  r.newest.body = '{"e":"<img src=x onerror=1>"}';
  const html = requestViewHtml(r, { compare: false, theme });
  assert.ok(html.includes('>418<') && !html.includes('<img'));
  r.newest.status = null;
  r.newest.state = 'timed out';
  assert.ok(requestViewHtml(r, { compare: false, theme }).includes('>timed out<'));
});

test('readWalkthroughData falls back to defaults when files are missing', () => {
  const data = readWalkthroughData('/nonexistent-dir');
  assert.deepStrictEqual(data, { requests: [], theme: DEFAULT_THEME });
  assert.strictEqual(readWalkthroughData(new URL('../fixtures/walkthrough', import.meta.url).pathname).requests.length, 1);
});

test('layout: the compare box sizes to its content and a spacer keeps the lower third free', () => {
  const html = requestViewHtml(request, { compare: true, theme });
  assert.match(html, /\.stage\{flex:none;/);
  assert.ok(!/\.stage\{[^}]*flex:1/.test(html) && !html.includes('33vh;overflow') && !html.includes('overflow:hidden'));
  assert.match(html, /\.spacer\{flex:1;min-height:33vh\}/);
  const stageAt = html.indexOf('class="stage" data-testid="compare"');
  assert.ok(stageAt > 0 && html.indexOf('data-testid="caption-space"') > html.indexOf('</div>', html.lastIndexOf('data-testid="after"')));
});
