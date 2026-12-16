import { test } from 'node:test';
import assert from 'node:assert';
import { mkdtempSync, readFileSync, writeFileSync, existsSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { runCommand, runOrReplay, saveRun, savedRun, scrubSecrets } from '../../src/v3/terminalRuns.ts';
import { terminalViewHtml, ansiToHtml } from '../../src/v3/views/terminal.ts';
import { DEFAULT_THEME } from '../../src/v3/views/frame.ts';
import { runAction } from '../../src/v3/actions.ts';
import { primeFromEarlierShots } from '../../src/v3/shoot.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { launchChromium } from '../../src/v3/playwright.ts';

const entry = (output: string, extra: object = {}) => ({ command: 'x', output, exitCode: 0, highlight: [], typed: false, ...extra });
const view = (e: ReturnType<typeof entry>[]) => terminalViewHtml(e, DEFAULT_THEME);
const opts = { cwd: tmpdir(), env: process.env };

test('runCommand merges stdout and stderr and reports the exit code', async () => {
  const r = await runCommand('echo out; echo err >&2; exit 3', { ...opts, timeoutMs: 5000 });
  assert.match(r.output, /out/);
  assert.match(r.output, /err/);
  assert.strictEqual(r.exitCode, 3);
  assert.strictEqual(r.timedOut, false);
});

test('runCommand kills the process group on timeout', async () => {
  const t = Date.now();
  const r = await runCommand('sleep 30 & sleep 30', { ...opts, timeoutMs: 300 });
  assert.strictEqual(r.timedOut, true);
  assert.ok(Date.now() - t < 5000);
});

test('a timed out run fails with a clear message', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'term-'));
  await assert.rejects(
    runOrReplay({ artifactsDir: dir, shotId: 's', projectRoot: dir, rerun: false, timeoutMs: 300 }, 0, 'sleep 30'),
    /run timed out after 0\.3 s: sleep 30/,
  );
});

test('a saved run is replayed without executing, and rerun executes again', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'term-'));
  const log = join(dir, 'log');
  const cmd = `echo hit >> ${log}; echo hello`;
  const ctx = { artifactsDir: dir, shotId: 'shot-a', projectRoot: dir, rerun: false };
  const first = await runOrReplay(ctx, 0, cmd);
  assert.strictEqual(first.output.trim(), 'hello');
  assert.ok(savedRun(dir, 'shot-a', 0));
  assert.ok(existsSync(join(dir, 'terminal', 'shot-a.json')));
  const again = await runOrReplay(ctx, 0, cmd);
  assert.strictEqual(again.output.trim(), 'hello');
  assert.strictEqual(readFileSync(log, 'utf8'), 'hit\n');
  await runOrReplay({ ...ctx, rerun: true }, 0, cmd);
  assert.strictEqual(readFileSync(log, 'utf8'), 'hit\nhit\n');
});

test('output over 22 lines shows 22 and a count, and leaves the caption space', () => {
  const html = view([entry(Array.from({ length: 50 }, (_, i) => `line ${i}`).join('\n'))]);
  assert.match(html, /line 21/);
  assert.doesNotMatch(html, /line 22</);
  assert.match(html, /… 28 more lines/);
  assert.ok(html.includes('data-testid="caption-space"'));
  assert.ok(!html.includes('class="bar"'));
});

test('ANSI green renders in the done colour, other escapes are stripped', () => {
  const html = ansiToHtml('\x1b[32mok\x1b[0m \x1b[2K\x1b[1A\x1b]0;title\x07end', DEFAULT_THEME);
  assert.match(html, new RegExp(`color:${DEFAULT_THEME.colors.done}[^>]*>ok<`));
  assert.ok(html.endsWith(' end'));
  assert.doesNotMatch(html, /\x1b|title/);
});

test('JSON output is pretty printed and highlighted', () => {
  const html = view([entry('{"a":1,"b":"x"}')]);
  assert.match(html, /<span class="k">&quot;a&quot;<\/span>/);
  assert.match(html, /<span class="n">1<\/span>/);
});

test('highlight marks matching lines; a non-zero exit shows an exit line; last entry is hooked', () => {
  const html = view([entry('one\ntwo', { highlight: ['two'], exitCode: 1 })]);
  assert.strictEqual(html.match(/data-term-highlight/g)!.length, 1);
  assert.match(html, /exit 1/);
  assert.match(html, /data-term-entry="last"/);
});

test('a command is shown verbatim with variables intact and escaped', () => {
  const html = view([entry('', { command: 'echo "$HOME" <b>' })]);
  assert.ok(html.includes('echo &quot;$HOME&quot; &lt;b&gt;'));
});

test('run without a context throws', async () => {
  await assert.rejects(runAction({} as any, { run: 'ls' }, 'http://x'), /run needs a shoot context/);
});

test('run types the command into the prompt and reveals the output', { skip: skipWithoutChromium }, async () => {
  const dir = mkdtempSync(join(tmpdir(), 'term-'));
  writeFileSync(join(dir, 'f'), '');
  const browser = await launchChromium();
  const page = await (await browser.newContext()).newPage();
  try {
    const transcript: any[] = [];
    const ctx = { artifactsDir: dir, shotId: 's', projectRoot: dir, data: { requests: [], theme: DEFAULT_THEME }, transcript, runIndex: 0, rerun: false };
    await runAction(page, { run: 'echo "$HOME" hi', highlight: ['hi'] }, 'http://x', ctx);
    assert.match(await page.locator('[data-term-input]').innerText(), /^echo "\$HOME" hi$/);
    assert.ok(await page.locator('[data-term-highlight]').isVisible());
    assert.strictEqual(transcript.length, 1);
  } finally {
    await browser.close();
  }
});

test('the newest entry stays inside the window when earlier entries overflow it', { skip: skipWithoutChromium }, async () => {
  const lines = Array.from({ length: 10 }, (_, i) => `line ${i}`).join('\n');
  const entries = [...Array.from({ length: 8 }, () => entry(lines)), entry(lines, { typed: true })];
  const browser = await launchChromium();
  const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
  try {
    await page.setContent(view(entries as any));
    const body = (await page.locator('.body').boundingBox())!;
    const last = (await page.locator('[data-term-entry="last"]').boundingBox())!;
    assert.ok(last.y >= body.y && last.y + last.height <= body.y + body.height + 0.5, `last ${last.y}+${last.height} outside body ${body.y}+${body.height}`);
  } finally {
    await browser.close();
  }
});

test('a shot replays its saved run from index 0 even when the transcript holds earlier shots', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'term-'));
  const log = join(dir, 'log');
  const cmd = `echo hit >> ${log}; echo hi`;
  const ctx = { artifactsDir: dir, shotId: 'b', projectRoot: dir, rerun: false };
  await runOrReplay(ctx, 0, cmd);
  const page = { setContent: async () => {}, locator: () => ({ focus: async () => {}, evaluate: async () => {} }), keyboard: { type: async () => {} } };
  const full = { ...ctx, data: { requests: [], theme: DEFAULT_THEME }, transcript: [entry('a'), entry('b')] as any[], runIndex: 0 };
  await runAction(page as any, { run: cmd }, 'http://x', full);
  assert.strictEqual(readFileSync(log, 'utf8'), 'hit\n');
  assert.strictEqual(full.runIndex, 1);
});

test('secret-looking environment values are redacted in saved runs and the view', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'term-'));
  process.env.FAKE_TOKEN = 'abcdef123456secret';
  try {
    const run = await runOrReplay({ artifactsDir: dir, shotId: 's', projectRoot: dir, rerun: false }, 0, 'echo $FAKE_TOKEN');
    const saved = readFileSync(join(dir, 'terminal', 's.json'), 'utf8');
    const html = view([entry(run.output)]);
    for (const text of [saved, html]) {
      assert.ok(!text.includes('abcdef123456secret'));
      assert.ok(text.includes('[redacted]'));
    }
    assert.strictEqual(scrubSecrets('x', { SHORT_KEY: 'abc' }), 'x');
  } finally {
    delete process.env.FAKE_TOKEN;
  }
});

test('extended SGR colours are skipped, not read as colours', () => {
  const html = ansiToHtml('\x1b[38;5;2mx\x1b[0m\x1b[38;2;0;1;2my', DEFAULT_THEME);
  assert.ok(!html.includes('style'));
});

test('a saved run is scrubbed before it primes a partial run', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'yak-prime-'));
  process.env.FAKE_TOKEN = 'abcdef-not-a-real-secret';
  try {
    saveRun(dir, 'a', 0, { command: 'echo x', output: 'key abcdef-not-a-real-secret', exitCode: 0 });
    const script = { shots: [{ id: 'a', do: [{ run: 'echo x' }] }, { id: 'b', do: [{ run: 'echo y' }] }] } as any;
    const ctx = { transcript: [] as any[] } as any;
    primeFromEarlierShots({ script, artifactsDir: dir } as any, script.shots[1], ctx);
    assert.strictEqual(ctx.transcript[0].output, 'key [redacted]');
  } finally {
    delete process.env.FAKE_TOKEN;
  }
});
