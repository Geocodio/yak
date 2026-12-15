import { test } from 'node:test';
import assert from 'node:assert';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, writeFileSync, mkdirSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { codeViewHtml } from '../../src/v3/views/code.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { launchChromium } from '../../src/v3/playwright.ts';
import { diffHunks, defaultBranch } from '../../src/v3/gitDiff.ts';
import { DEFAULT_THEME } from '../../src/v3/views/frame.ts';

const git = (cwd: string, ...args: string[]) =>
  execFileSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', ...args], { cwd, encoding: 'utf8' }).trim();

/** A repo with a base commit on main and a change commit that edits two PHP files. */
function makeRepo(): { dir: string; sha: string } {
  const dir = mkdtempSync(join(tmpdir(), 'yak-code-'));
  git(dir, 'init', '-q', '-b', 'main');
  mkdirSync(join(dir, 'app'));
  writeFileSync(join(dir, 'app/Order.php'), '<?php\n\nfunction total(): int\n{\n    return 1;\n}\n');
  writeFileSync(join(dir, 'notes.zzz'), 'one\ntwo\n');
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'base');
  git(dir, 'checkout', '-q', '-b', 'change');
  writeFileSync(join(dir, 'app/Order.php'), '<?php\n\nfunction total(): int\n{\n    $label = "open";\n    $count = 42;\n    return 1;\n}\n');
  writeFileSync(join(dir, 'notes.zzz'), 'one\ntwo <b>\nthree\n');
  git(dir, 'commit', '-q', '-am', 'change');
  return { dir, sha: git(dir, 'rev-parse', 'HEAD') };
}

test('diffHunks returns new-side ranges per file', () => {
  const { dir } = makeRepo();
  const hunks = diffHunks(dir, 'main');
  assert.deepStrictEqual(hunks.get('app/Order.php'), [[5, 6]]);
  assert.deepStrictEqual(hunks.get('notes.zzz'), [[2, 3]]);
});

test('PHP keyword and string get different colours', async () => {
  const { dir } = makeRepo();
  const html = await codeViewHtml({ path: 'app/Order.php', lines: [3, 8], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  const colourOf = (text: string) => html.match(new RegExp(`<span style="color:(#[0-9a-fA-F]+)[^"]*">${text}<`))?.[1];
  assert.ok(colourOf('function') && colourOf('&quot;open&quot;'));
  assert.notStrictEqual(colourOf('function'), colourOf('&quot;open&quot;'));
  assert.ok(html.includes('data-testid="code"'));
});

test('title names the path and the nine-character commit', async () => {
  const { dir, sha } = makeRepo();
  const html = await codeViewHtml({ path: 'app/Order.php', lines: [3, 4], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  assert.ok(html.includes(`app/Order.php · read from git at ${sha.slice(0, 9)}`));
});

test('unknown extension renders as escaped plain text', async () => {
  const { dir } = makeRepo();
  const html = await codeViewHtml({ path: 'notes.zzz', lines: [1, 3], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  assert.ok(html.includes('two &lt;b&gt;') && !html.includes('<b>'));
});

test('added lines are marked with diff, context lines are not, and diff false marks none', async () => {
  const { dir } = makeRepo();
  const on = await codeViewHtml({ path: 'app/Order.php', lines: [3, 8], diff: true, projectRoot: dir, theme: DEFAULT_THEME });
  assert.strictEqual(on.split('data-testid="added"').length - 1, 2);
  assert.ok(/data-line="5"[^>]*data-testid="added"/.test(on) && !/data-line="3"[^>]*data-testid="added"/.test(on));
  const off = await codeViewHtml({ path: 'app/Order.php', lines: [3, 8], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  assert.ok(!off.includes('data-testid="added"'));
});

test('line numbers show and long lines wrap with a hanging indent', async () => {
  const { dir } = makeRepo();
  writeFileSync(join(dir, 'long.php'), `<?php\n    $x = "${'a'.repeat(120)}";\n`);
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'long');
  const html = await codeViewHtml({ path: 'long.php', lines: [1, 2], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  assert.ok(html.includes('white-space:pre-wrap'));
  assert.ok(html.includes('class="no"') && html.includes('>2<'));
  assert.ok(html.includes('padding-left:8ch;text-indent:-4ch'));
});

test('code is clamped to 18 lines and leaves the lower third for the caption', async () => {
  const { dir } = makeRepo();
  writeFileSync(join(dir, 'big.php'), Array.from({ length: 60 }, (_, i) => `$a${i} = ${i};`).join('\n') + '\n');
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'big');
  const html = await codeViewHtml({ path: 'big.php', lines: [1, 60], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  assert.strictEqual(html.split('class="row').length - 1, 18);
  assert.ok(html.includes('data-testid="caption-space"') && html.includes('height:66vh'));
});

test('18 lines fit in the top two thirds of a 1440x900 viewport at 16px or more', { skip: skipWithoutChromium }, async () => {
  const { dir } = makeRepo();
  writeFileSync(join(dir, 'big.php'), Array.from({ length: 40 }, (_, i) => `$a${i} = ${i};`).join('\n') + '\n');
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'big');
  const html = await codeViewHtml({ path: 'big.php', lines: [1, 18], diff: false, projectRoot: dir, theme: DEFAULT_THEME });
  const browser = await launchChromium();
  try {
    for (const [width, height] of [[1440, 900]]) {
      const page = await (await browser.newContext({ viewport: { width, height } })).newPage();
      await page.setContent(html);
      const box = await page.locator('[data-testid=code]').boundingBox();
      const scroll = await page.locator('.src').evaluate((el) => el.scrollHeight - el.clientHeight);
      const font = await page.locator('.src').evaluate((el) => parseFloat(getComputedStyle(el).fontSize));
      assert.ok(font >= 16, `font ${font}`);
      assert.ok(box!.height < (height * 2) / 3, `box ${box!.height} at ${height}`);
      assert.ok(scroll <= 1, `code overflows by ${scroll}px at ${height}`);
    }
  } finally {
    await browser.close();
  }
});

test('diffHunks works in a repo whose only branch is master', () => {
  const dir = mkdtempSync(join(tmpdir(), 'yak-master-'));
  git(dir, 'init', '-q', '-b', 'master');
  writeFileSync(join(dir, 'a.txt'), 'one\n');
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'base');
  git(dir, 'checkout', '-q', '-b', 'change');
  writeFileSync(join(dir, 'a.txt'), 'one\ntwo\n');
  git(dir, 'commit', '-q', '-am', 'change');
  assert.strictEqual(defaultBranch(dir), 'master');
  assert.deepStrictEqual(diffHunks(dir, defaultBranch(dir)).get('a.txt'), [[2, 2]]);
  assert.throws(() => diffHunks(dir, 'nope'), /cannot diff against nope/);
});
