import { test } from 'node:test';
import assert from 'node:assert';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';
import { execFileSync } from 'node:child_process';
import { startStaticServer } from '../support/server.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { moveFile, opensScene, shoot, ShotFailedError } from '../../src/v3/shoot.ts';
import type { Script, Shot } from '../../src/v3/types.ts';

const here = dirname(fileURLToPath(import.meta.url));
const siteRoot = join(here, '..', 'fixtures', 'site');

function twoShotScript(): Script {
  return {
    version: 3,
    title: 'Fixture walkthrough',
    summary: ['A target paragraph', 'A second page'],
    shots: [
      {
        id: 'target',
        chapter: 'The first page',
        say: 'The first page now highlights the target paragraph in the second section.',
        do: [{ navigate: '/' }, { scroll_to: '#target' }],
        focus: '#target',
      },
      {
        id: 'second',
        chapter: 'The second page',
        say: 'Following the link opens the second page with its detail block.',
        do: [{ click: '#go' }, { scroll_to: '#detail-target' }],
        focus: '#detail-target',
      },
    ],
    screenshots: [{ id: 'target-shot', caption: 'The target paragraph', after_shot: 'target' }],
  };
}

test('shoots a two-shot script into clips, stills and a manifest', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  try {
    const manifest = await shoot({
      script: twoShotScript(),
      base: server.url,
      artifactsDir,
      width: 900,
      height: 700,
      skipPreflight: true,
    });

    assert.strictEqual(manifest.version, 3);
    assert.strictEqual(manifest.width, 900);
    assert.strictEqual(manifest.height, 700);
    assert.strictEqual(manifest.base, server.url);
    assert.strictEqual(manifest.shots.length, 2);

    for (const shotEntry of manifest.shots) {
      assert.strictEqual(shotEntry.clip, `shots/${shotEntry.id}.webm`);
      assert.strictEqual(shotEntry.still, `stills/${shotEntry.id}.png`);
      assert.ok(existsSync(join(artifactsDir, shotEntry.clip)), `${shotEntry.clip} should exist`);
      assert.ok(statSync(join(artifactsDir, shotEntry.clip)).size > 0);
      assert.ok(existsSync(join(artifactsDir, shotEntry.still)), `${shotEntry.still} should exist`);
      assert.ok(shotEntry.end > shotEntry.start, 'end must follow start');
      assert.ok(shotEntry.start >= 0);
      assert.ok(shotEntry.rect !== null, 'focus should produce a rect');
      assert.ok(shotEntry.rect!.w > 0 && shotEntry.rect!.h > 0);
      assert.match(shotEntry.url, /^http:\/\/127\.0\.0\.1:\d+\//);
    }

    // Each shot's action time is at least the sum of its settles.
    assert.ok(manifest.shots[0].end - manifest.shots[0].start >= 0.5);

    // The second shot carries on the first one's take: same recording, later in it, so the cut runs straight on.
    const [first, second] = manifest.shots;
    assert.strictEqual(first.joined, false);
    assert.strictEqual(second.joined, true);
    assert.ok(second.start >= first.end, 'the second shot starts after the first ends in the shared take');
    assert.strictEqual(statSync(join(artifactsDir, first.clip)).size, statSync(join(artifactsDir, second.clip)).size);

    // The click is logged where the cursor landed, inside the edit, and its settle is a gap.
    const click = second.events.find((e) => e.kind === 'click');
    assert.ok(click && click.at >= second.start && click.at <= second.end, 'the click is inside the edit');
    assert.ok(second.gaps.length > 0 && second.gaps.every(([from, to]) => from >= second.start && to <= second.end && to > from));

    // Filmed at twice the viewport so the cut can zoom without going soft.
    const size = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height', '-of', 'csv=p=0', join(artifactsDir, second.clip)], { encoding: 'utf8' }).trim();
    assert.strictEqual(size, '1800,1400');
    // ...with the page filling the frame, not padded into its top-left quarter with gray.
    const corner = execFileSync('ffmpeg', ['-v', 'error', '-sseof', '-0.3', '-i', join(artifactsDir, second.clip), '-frames:v', '1', '-vf', 'crop=2:2:1790:1390', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
    assert.ok(Math.abs(corner[0] - 128) + Math.abs(corner[1] - 128) + Math.abs(corner[2] - 128) > 30, `corner is ${[...corner]}, the recorder's gray padding`);

    const written = JSON.parse(readFileSync(join(artifactsDir, 'manifest.json'), 'utf8'));
    assert.deepStrictEqual(written.shots.map((s: { id: string }) => s.id), ['target', 'second']);
    assert.ok(existsSync(join(artifactsDir, 'script.json')), 'the linted script is copied into the artifacts dir');
  } finally {
    await server.close();
  }
});

test('a shot that carries on the take keeps what the page held, and a navigate opens a new take', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const typed: Record<string, string> = {};
  try {
    const script = twoShotScript();
    script.shots = [
      { id: 'type', chapter: 'One flow', say: 'Typing a search.', do: [{ navigate: '/' }, { fill: '#q', value: 'orders' }], focus: '#q' },
      { id: 'scroll', chapter: 'One flow', say: 'The search is still there.', do: [{ scroll_to: '#target' }] },
      { id: 'again', chapter: 'One flow', say: 'A fresh page.', do: [{ navigate: '/' }, { scroll_to: '#q' }] },
    ];
    script.screenshots = [{ id: 'search', caption: 'The search', after_shot: 'type' }];
    const manifest = await shoot({
      script, base: server.url, artifactsDir, width: 800, height: 600, skipPreflight: true,
      inspect: async (shot, page) => { typed[shot.id] = await page.locator('#q').inputValue(); },
    });
    assert.deepStrictEqual(typed, { type: 'orders', scroll: 'orders', again: '' });
    assert.deepStrictEqual(manifest.shots.map((s) => s.joined), [false, true, false]);
  } finally {
    await server.close();
  }
});

test('opensScene: a navigate, a request, code or a drawing opens a scene; a run only after another kind', () => {
  const shot = (action: Record<string, unknown>) => ({ id: 's', chapter: 'c', say: 's', do: [action] }) as Shot;
  assert.strictEqual(opensScene(shot({ click: 'a' }), 'page'), false);
  assert.strictEqual(opensScene(shot({ click: 'a' }), null), true);
  assert.strictEqual(opensScene(shot({ navigate: '/' }), 'page'), true);
  assert.strictEqual(opensScene(shot({ request: 'r' }), 'request'), true);
  assert.strictEqual(opensScene(shot({ run: 'ls' }), 'terminal'), false);
  assert.strictEqual(opensScene(shot({ run: 'ls' }), 'page'), true);
  assert.strictEqual(opensScene(shot({ step: 2 }), 'visual'), false);
});

test('a shot whose selector never resolves fails after one retry', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const script = twoShotScript();
  script.shots[1].do = [{ click: '#does-not-exist' }];
  script.shots[1].focus = undefined;
  try {
    await assert.rejects(
      () => shoot({ script, base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true }),
      (error: Error) => error instanceof ShotFailedError && error.shotId === 'second' && /does-not-exist/.test(error.message),
    );
  } finally {
    await server.close();
  }
});

test('--only re-shoots one shot and updates its manifest entry in place', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  try {
    const first = await shoot({
      script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true,
    });
    const before = JSON.stringify(first.shots[0]);

    const updated = await shoot({
      script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, only: 'second', skipPreflight: true,
    });

    assert.strictEqual(updated.shots.length, 2, 'the other shot survives');
    assert.strictEqual(JSON.stringify(updated.shots[0]), before, 'the untouched shot keeps its entry');
    assert.ok(existsSync(join(artifactsDir, 'shots/second.webm')));
  } finally {
    await server.close();
  }
});

test('a failed shot still writes the shots recorded before it, and --only completes the manifest', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const broken = twoShotScript();
  broken.shots[1].do = [{ click: '#does-not-exist' }];
  broken.shots[1].focus = undefined;
  try {
    await assert.rejects(
      () => shoot({ script: broken, base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true }),
      ShotFailedError,
    );
    const partial = JSON.parse(readFileSync(join(artifactsDir, 'manifest.json'), 'utf8'));
    assert.deepStrictEqual(partial.shots.map((s: { id: string }) => s.id), ['target']);

    const completed = await shoot({
      script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, only: 'second', skipPreflight: true,
    });
    assert.deepStrictEqual(completed.shots.map((s) => s.id), ['target', 'second']);
  } finally {
    await server.close();
  }
});

test('--from re-shoots a shot and every shot after it, keeping the earlier ones', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const script = twoShotScript();
  script.shots.splice(1, 0, { ...script.shots[0], id: 'middle' });
  try {
    const first = await shoot({ script, base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true });
    const before = JSON.stringify(first.shots[0]);

    const resumed = await shoot({ script, base: server.url, artifactsDir, width: 900, height: 700, from: 'middle', skipPreflight: true });

    assert.deepStrictEqual(resumed.shots.map((s) => s.id), ['target', 'middle', 'second']);
    assert.strictEqual(JSON.stringify(resumed.shots[0]), before, 'the shot before --from keeps its entry');
  } finally {
    await server.close();
  }
});

test('a shot opening with navigate starts its clock after the navigation settles', { skip: skipWithoutChromium }, async () => {
  // Every response is delayed, so a clock started before the navigation would
  // read well under the delay and one started after it cannot.
  const responseDelayMs = 1200;
  const server = await startStaticServer(siteRoot, { delayMs: responseDelayMs });
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const script = twoShotScript();
  script.shots = [script.shots[0]];
  script.screenshots = [];
  try {
    const manifest = await shoot({
      script, base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true,
    });

    assert.ok(
      manifest.shots[0].start >= responseDelayMs / 1000,
      `start (${manifest.shots[0].start}s) must fall after the navigation settled (>= ${responseDelayMs / 1000}s)`,
    );
    assert.ok(manifest.shots[0].end - manifest.shots[0].start >= 1.0);
    assert.match(manifest.shots[0].url, /^http:\/\/127\.0\.0\.1:\d+\/$/);
  } finally {
    await server.close();
  }
});

test('moveFile falls back to copy when rename cannot cross filesystems', () => {
  const dir = mkdtempSync(join(tmpdir(), 'yak-move-'));
  const source = join(dir, 'clip.webm');
  const destination = join(dir, 'moved.webm');
  writeFileSync(source, 'video-bytes');

  const exdev = Object.assign(new Error('EXDEV: cross-device link not permitted'), { code: 'EXDEV' });
  moveFile(source, destination, () => {
    throw exdev;
  });

  assert.ok(!existsSync(source), 'the source is removed after the fallback copy');
  assert.strictEqual(readFileSync(destination, 'utf8'), 'video-bytes');
});

test('moveFile rethrows a rename failure it cannot recover from', () => {
  const dir = mkdtempSync(join(tmpdir(), 'yak-move-'));
  const enoent = Object.assign(new Error('ENOENT: no such file'), { code: 'ENOENT' });
  assert.throws(
    () =>
      moveFile(join(dir, 'missing.webm'), join(dir, 'out.webm'), () => {
        throw enoent;
      }),
    /ENOENT/,
  );
});

test('captures a screenshot after the named shot', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  try {
    const manifest = await shoot({
      script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true,
    });
    assert.strictEqual(manifest.screenshots.length, 1);
    const entry = manifest.screenshots[0];
    assert.strictEqual(entry.id, 'target-shot');
    assert.strictEqual(entry.file, 'screenshots/target-shot.png');
    assert.strictEqual(entry.caption, 'The target paragraph');
    assert.ok(existsSync(join(artifactsDir, entry.file)));
    assert.ok(statSync(join(artifactsDir, entry.file)).size > 0);
  } finally {
    await server.close();
  }
});

test('a screenshot with its own do list is captured standalone', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const script = twoShotScript();
  script.screenshots = [
    { id: 'standalone', caption: 'The second page on its own', do: [{ navigate: '/second.html' }, { scroll_to: '#detail' }] },
  ];
  try {
    const manifest = await shoot({
      script, base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true,
    });
    assert.strictEqual(manifest.screenshots.length, 1);
    assert.ok(existsSync(join(artifactsDir, 'screenshots/standalone.png')));
  } finally {
    await server.close();
  }
});

test('the screenshot hides the synthetic cursor', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  try {
    await shoot({ script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true });
    // The still (cursor visible) and the screenshot (cursor hidden) are taken
    // at the same moment, so any difference proves the cursor was hidden.
    const still = readFileSync(join(artifactsDir, 'stills/target.png'));
    const screenshot = readFileSync(join(artifactsDir, 'screenshots/target-shot.png'));
    assert.notStrictEqual(still.length, screenshot.length);
  } finally {
    await server.close();
  }
});

test('--only keeps screenshots belonging to shots it did not re-shoot', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  try {
    await shoot({ script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, skipPreflight: true });
    const updated = await shoot({
      script: twoShotScript(), base: server.url, artifactsDir, width: 900, height: 700, only: 'second', skipPreflight: true,
    });
    assert.strictEqual(updated.screenshots.length, 1);
    assert.strictEqual(updated.screenshots[0].id, 'target-shot');
    assert.ok(existsSync(join(artifactsDir, 'screenshots/target-shot.png')));
  } finally {
    await server.close();
  }
});

// Finding 5: skipPreflight is a test-only escape hatch — every other test in
// this file sets it, so shoot()'s own preflight path (the branch guarded by
// `if (opts.skipPreflight !== true)`) needs at least one test that runs it
// for real, against the passing fixture site.
test('shoot() runs its own asset preflight when skipPreflight is not set', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  const projectRoot = mkdtempSync(join(tmpdir(), 'yak-shoot-empty-root-'));
  const script = twoShotScript();
  script.shots = [script.shots[0]];
  try {
    const manifest = await shoot({
      script,
      base: server.url,
      artifactsDir,
      width: 900,
      height: 700,
      projectRoot,
      // skipPreflight intentionally omitted — this exercises shoot()'s real
      // asset preflight against a page that should pass it.
    });
    assert.strictEqual(manifest.shots.length, 1);
    assert.ok(existsSync(join(artifactsDir, manifest.shots[0].clip)));
  } finally {
    await server.close();
  }
});

const fixtureDir = join(here, '..', 'fixtures', 'walkthrough');

function makeRepo(): string {
  const git = (cwd: string, ...args: string[]) =>
    execFileSync('git', ['-c', 'user.name=t', '-c', 'user.email=t@example.com', ...args], { cwd, encoding: 'utf8' });
  const dir = mkdtempSync(join(tmpdir(), 'yak-shoot-repo-'));
  git(dir, 'init', '-q', '-b', 'main');
  writeFileSync(join(dir, 'total.php'), '<?php\n\nfunction total(): int\n{\n    return 1;\n}\n');
  git(dir, 'add', '.');
  git(dir, 'commit', '-q', '-m', 'base');
  git(dir, 'checkout', '-q', '-b', 'change');
  writeFileSync(join(dir, 'total.php'), '<?php\n\nfunction total(): int\n{\n    $count = 42;\n    return $count;\n}\n');
  git(dir, 'commit', '-q', '-am', 'change');
  return dir;
}

const DIAGRAM = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 100"><title>Order flow</title><rect data-step="1" width="80" height="40"/><rect data-step="2" x="100" width="80" height="40"/></svg>';

function nonPageScript(): Script {
  const say = 'This view shows the change in plain words for the reviewer.';
  return {
    version: 3, title: 'Non-page shots', summary: ['One', 'Two'],
    shots: [
      { id: 'req', chapter: 'Request', say, do: [{ request: 'List orders, over the rate limit', compare: true }] },
      { id: 'term', chapter: 'Terminal', say, do: [{ run: 'echo hi', highlight: ['hi'] }] },
      { id: 'term2', chapter: 'Terminal', say, do: [{ run: 'echo yo' }] },
      { id: 'code', chapter: 'Code', say, do: [{ code: 'total.php', lines: '3-7' }] },
      { id: 'vis', chapter: 'Diagram', say, do: [{ show: 'visuals/diagram.svg' }, { step: 1 }] },
      { id: 'vis2', chapter: 'Diagram', say, do: [{ step: 2 }] },
    ],
    screenshots: [],
  };
}

test('shoots a request, terminal, code and visual shot', { skip: skipWithoutChromium }, async () => {
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  mkdirSync(join(artifactsDir, 'visuals'));
  writeFileSync(join(artifactsDir, 'visuals/diagram.svg'), DIAGRAM);
  process.env.YAK_WALKTHROUGH_DIR = fixtureDir;
  const seen: Record<string, { cursor: number; entries: number; revealed: string | null }> = {};
  try {
    const manifest = await shoot({
      script: nonPageScript(), artifactsDir, width: 640, height: 480, projectRoot: makeRepo(),
      inspect: async (shot, page) => {
        seen[shot.id] = {
          cursor: await page.locator('#__yak_cursor').count(),
          entries: await page.locator('.entry').count(),
          revealed: await page.locator('[data-testid=visual]').first().getAttribute('data-revealed').catch(() => null),
        };
      },
    });

    assert.strictEqual(manifest.shots.length, 6);
    for (const entry of manifest.shots) {
      assert.ok(statSync(join(artifactsDir, entry.clip)).size > 0, `${entry.clip} exists`);
      assert.ok(existsSync(join(artifactsDir, entry.still)));
    }
    assert.match(manifest.shots.find((s) => s.kind === 'code')!.title!, /^total\.php · read from git at [0-9a-f]{9}$/);
    assert.deepStrictEqual(manifest.shots.filter((s) => s.kind !== 'code').map((s) => [s.kind, s.title]), [
      ['request', 'API request · List orders, over the rate limit'],
      ['terminal', 'Terminal'],
      ['terminal', 'Terminal'],
      ['visual', 'Order flow'],
      ['visual', 'Order flow'],
    ]);
    // The view loads before the clock starts; for a terminal only the typing is filmed.
    for (const id of ['req', 'code', 'vis']) assert.ok(manifest.shots.find((s) => s.id === id)!.start >= 0.8, `${id} starts after its view loaded`);
    const term = manifest.shots.find((s) => s.id === 'term')!;
    assert.ok(term.end - term.start >= 1.0, 'the typing is inside the clip');
    assert.ok(term.gaps.some(([from, to]) => from >= term.start && to <= term.end && to - from > 0.3), 'the typing is a gap the cut speeds up');
    // No synthetic cursor on non-page shots.
    for (const id of Object.keys(seen)) assert.strictEqual(seen[id].cursor, 0, `${id} has no cursor`);
    // A terminal shot after a terminal shot keeps the earlier entry and types only its own.
    assert.strictEqual(seen.term.entries, 1);
    assert.strictEqual(seen.term2.entries, 2);
    // A step-only shot restores the visual with the earlier step revealed.
    assert.strictEqual(seen.vis.revealed, '1');
    assert.strictEqual(seen.vis2.revealed, '2');
  } finally {
    delete process.env.YAK_WALKTHROUGH_DIR;
  }
});

test('a script with no navigate needs no base and skips the asset preflight', { skip: skipWithoutChromium }, async () => {
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  process.env.YAK_WALKTHROUGH_DIR = fixtureDir;
  const script = nonPageScript();
  script.shots = [script.shots[0]];
  try {
    const manifest = await shoot({ script, artifactsDir, width: 900, height: 700, projectRoot: mkdtempSync(join(tmpdir(), 'yak-empty-')) });
    assert.strictEqual(manifest.shots.length, 1);
  } finally {
    delete process.env.YAK_WALKTHROUGH_DIR;
  }
});

test('--only on a terminal shot redraws earlier entries without running them again', { skip: skipWithoutChromium }, async () => {
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-shoot-'));
  process.env.YAK_WALKTHROUGH_DIR = fixtureDir;
  const say = 'This view shows the change in plain words for the reviewer.';
  const marker = join(artifactsDir, 'ran-a');
  const script = nonPageScript();
  script.shots = [
    { id: 'a', chapter: 'Terminal', say, do: [{ run: `echo a >> ${marker}` }] },
    { id: 'b', chapter: 'Terminal', say, do: [{ run: 'echo b' }] },
    { id: 'c', chapter: 'Diagram', say, do: [{ step: 1 }] },
  ];
  const root = mkdtempSync(join(tmpdir(), 'yak-empty-'));
  let entries = 0;
  try {
    await shoot({ script, artifactsDir, width: 640, height: 480, projectRoot: root, only: 'a' });
    await shoot({
      script, artifactsDir, width: 640, height: 480, projectRoot: root, only: 'b',
      inspect: async (_shot, page) => { entries = await page.locator('.entry').count(); },
    });
    assert.strictEqual(entries, 2);
    assert.strictEqual(readFileSync(marker, 'utf8'), 'a\n', 'the first command ran once');
    await assert.rejects(() => shoot({ script, artifactsDir, width: 640, height: 480, projectRoot: root, only: 'c' }), /start from the shot that opens the view/);
  } finally {
    delete process.env.YAK_WALKTHROUGH_DIR;
  }
});
