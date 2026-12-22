import { test } from 'node:test';
import assert from 'node:assert';
import { execFileSync } from 'node:child_process';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { startStaticServer } from '../support/server.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { bringOnScreen, holdFocus } from '../../src/v3/focus.ts';
import { launchChromium } from '../../src/v3/playwright.ts';
import { shoot } from '../../src/v3/shoot.ts';
import type { Action, ManifestShot } from '../../src/v3/types.ts';

const siteRoot = join(dirname(fileURLToPath(import.meta.url)), '..', 'fixtures', 'site');
const WIDTH = 900;
const HEIGHT = 700;

async function film(path: string, actions: Action[], focus: string): Promise<{ shot: ManifestShot; heldColor: number[] }> {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-focus-'));
  try {
    const manifest = await shoot({
      script: {
        version: 3, title: 'Focus', summary: ['Focus'], screenshots: [],
        shots: [{ id: 'shot', chapter: 'Focus', say: 'The detail is open.', do: [{ navigate: path }, ...actions], focus }],
      },
      base: server.url, artifactsDir, width: WIDTH, height: HEIGHT, skipPreflight: true,
    });
    const shot = manifest.shots[0];
    const rect = shot.rect!;
    // The right end of the focus, clear of the cursor, in the frame the cut holds. Footage is 2x.
    const crop = `crop=2:2:${Math.round((rect.x + rect.w - 20) * 2)}:${Math.round((rect.y + rect.h / 2) * 2)}`;
    const pixel = execFileSync('ffmpeg', ['-v', 'error', '-ss', String(shot.end), '-i', join(artifactsDir, shot.clip), '-frames:v', '1', '-vf', crop, '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
    return { shot, heldColor: [...pixel.subarray(0, 3)] };
  } finally {
    await server.close();
  }
}

function assertRed(color: number[]): void {
  assert.ok(color[0] > 200 && color[1] < 60 && color[2] < 60, `the held frame shows ${color} inside the highlight, not the red focus`);
}

test('a focus below the fold of an inner scroll area is scrolled into the footage', { skip: skipWithoutChromium }, async () => {
  const { shot, heldColor } = await film('/focus.html', [{ hover: '#open' }], '#far');
  assert.ok(shot.rect!.y >= 0 && shot.rect!.y + shot.rect!.h <= HEIGHT, `rect ${JSON.stringify(shot.rect)} is inside the frame`);
  assertRed(heldColor);
});

test('a focus that the page pushes down late is highlighted where it ends up', { skip: skipWithoutChromium }, async () => {
  const { shot, heldColor } = await film('/focus.html?push=1700', [{ click: '#open' }], '#detail');
  assert.strictEqual(shot.rect!.y, 210);
  assertRed(heldColor);
});

test('the wait for a focus to hold still is a gap the cut speeds up', { skip: skipWithoutChromium }, async () => {
  const { shot, heldColor } = await film('/focus.html?grow=4500', [{ click: '#open' }], '#detail');
  assertRed(heldColor);
  const [from, to] = shot.gaps.at(-1)!;
  assert.ok(to - from > 1.5, `the last gap lasts ${(to - from).toFixed(2)}s`);
  assert.ok(Math.abs(to - shot.end) < 0.01, 'the gap runs up to the held frame');
});

test('a focus that closes before the shot ends fails the shot', { skip: skipWithoutChromium }, async () => {
  await assert.rejects(() => film('/focus.html?close=1700', [{ click: '#open' }], '#detail'), /focus is not on screen when the shot ends: #detail/);
});

test('a click never changes the footage before the moment it is logged', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const artifactsDir = mkdtempSync(join(tmpdir(), 'yak-focus-'));
  try {
    const manifest = await shoot({
      script: {
        version: 3, title: 'Clock', summary: ['Clock'], screenshots: [],
        shots: [{ id: 'shot', chapter: 'Clock', say: 'The detail is open.', do: [{ navigate: '/focus.html' }, { click: '#open' }] }],
      },
      base: server.url, artifactsDir, width: WIDTH, height: HEIGHT, skipPreflight: true,
    });
    const click = manifest.shots[0].events.find((event) => event.kind === 'click')!;
    const footage = execFileSync('ffmpeg', ['-v', 'error', '-i', join(artifactsDir, manifest.shots[0].clip), '-vf', 'fps=50,crop=2:2:1600:200', '-f', 'rawvideo', '-pix_fmt', 'rgb24', '-']);
    let opened = 0;
    while (opened * 12 < footage.length && !(footage[opened * 12] > 200 && footage[opened * 12 + 1] < 60)) opened += 1;
    const late = opened / 50 - click.at;
    // The footage has 25 frames a second, so allow it to round down by one.
    assert.ok(late >= -0.04 && late < 0.4, `the panel opens ${late.toFixed(2)}s after its click in the footage`);
  } finally {
    await server.close();
  }
});

test('a hidden focus is refused, and one larger than the screen is cut to what shows', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const browser = await launchChromium();
  try {
    const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
    await page.goto(`${server.url}/focus.html`);
    const focusOn = async (selector: string) => {
      await bringOnScreen(page, selector);
      return holdFocus(page, selector);
    };
    await assert.rejects(() => focusOn('#faded-text'), /focus is not on screen/);
    const drawn = await focusOn('#drawn');
    assert.deepStrictEqual([drawn.rect.w, drawn.rect.h], [80, 40]);
    const tall = await focusOn('#scroller .space');
    assert.ok(tall.rect.y >= 0 && tall.rect.y + tall.rect.h <= HEIGHT, `rect ${JSON.stringify(tall.rect)} is inside the frame`);
  } finally {
    await browser.close();
    await server.close();
  }
});

test('a focus cut off at the top is scrolled clear of a sticky header', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(siteRoot);
  const browser = await launchChromium();
  try {
    const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
    await page.goto(`${server.url}/focus.html`);
    await page.evaluate(() => {
      document.body.insertAdjacentHTML('beforeend', '<header style="position:fixed;inset:0 0 auto;height:80px;background:#000"></header>');
      document.getElementById('far')!.scrollIntoView();
      document.getElementById('scroller')!.scrollBy(0, 50);
    });
    await bringOnScreen(page, '#far');
    const { rect } = await holdFocus(page, '#far');
    assert.ok(rect.y >= 80, `the focus sits at y ${rect.y}, under the 80px header`);
  } finally {
    await browser.close();
    await server.close();
  }
});

for (const [name, query, formTop] of [
  ['keeps its visible top', 'modal=0', 150],
  ['is scrolled to its top when it is out of view', 'modal=0&above=600', 150],
  ['stays where it is when it fills the area', 'modal=100', 50],
] as const) {
  test(`a focus taller than its scroll area ${name}, with the cursor on it`, { skip: skipWithoutChromium }, async () => {
    const server = await startStaticServer(siteRoot);
    const seen = { formTop: 0, cursorTop: 0 };
    try {
      const manifest = await shoot({
        script: {
          version: 3, title: 'Modal', summary: ['Modal'], screenshots: [],
          shots: [{ id: 'shot', chapter: 'Modal', say: 'The form is open.', do: [{ navigate: `/focus.html?${query}` }], focus: '#tall' }],
        },
        base: server.url, artifactsDir: mkdtempSync(join(tmpdir(), 'yak-focus-')), width: WIDTH, height: HEIGHT, skipPreflight: true,
        inspect: async (_shot, page) => {
          seen.formTop = await page.locator('#tall').evaluate((form) => form.getBoundingClientRect().top);
          seen.cursorTop = await page.locator('#__yak_cursor').evaluate((cursor) => cursor.getBoundingClientRect().top);
        },
      });
      assert.ok(Math.abs(seen.formTop - formTop) <= 1, `the form starts at y ${seen.formTop}, not ${formTop}`);
      assert.ok(seen.cursorTop >= 150 && seen.cursorTop <= 550, `the cursor is at y ${seen.cursorTop}, outside the modal`);
      const { y, h } = manifest.shots[0].rect!;
      assert.deepStrictEqual([Math.round(y), Math.round(h)], [150, 400]);
    } finally {
      await server.close();
    }
  });
}

for (const [name, pageTop, panelTop, inset, focusTop] of [
  ['below the fold', 0, 0, 0, 150],
  ['cut off at the top', 1300, 0, 0, 150],
  ['cut off at the top and scrolled part way', 1300, 100, 0, 50],
  ['below the fold, with the focus off to the side', 0, 0, 2000, 150],
] as const) {
  test(`a focus taller than its panel shows in the middle of the window, clear of a sticky header: ${name}`, { skip: skipWithoutChromium }, async () => {
    const browser = await launchChromium();
    try {
      const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
      await page.setContent(`<body style="margin:0"><header style="position:fixed;inset:0 0 auto;height:80px;background:#000"></header>
        <div style="height:1200px"></div>
        <div id="panel" style="height:400px;overflow:auto"><div style="overflow:hidden;width:max-content"><div id="tall" style="margin-left:${inset}px;width:300px;height:600px;background:red"></div></div></div>
        <div style="height:1200px"></div></body>`);
      await page.evaluate(([y, inner]) => {
        window.scrollTo(0, y);
        document.getElementById('panel')!.scrollTop = inner;
      }, [pageTop, panelTop]);
      const rect = await bringOnScreen(page, '#tall');
      const top = await page.locator('#tall').evaluate((element) => element.getBoundingClientRect().top);
      assert.deepStrictEqual({ top: Math.round(top), y: Math.round(rect.y), w: Math.round(rect.w) }, { top: focusTop, y: 150, w: 300 });
    } finally {
      await browser.close();
    }
  });
}

test('a tall focus off to the side of a board, inside a shorter scroll area, is scrolled into view', { skip: skipWithoutChromium }, async () => {
  const browser = await launchChromium();
  try {
    const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
    await page.setContent(`<body style="margin:0"><div style="height:1200px"></div>
      <main style="height:400px;overflow:auto"><div style="height:500px"></div><div style="overflow-x:auto"><div style="width:3000px">
        <div id="column" style="margin-left:2000px;width:300px;height:600px;background:red"></div></div></div></main>
      <div style="height:1200px"></div></body>`);
    const rect = await bringOnScreen(page, '#column');
    assert.deepStrictEqual([rect.y, rect.w, rect.h].map(Math.round), [150, 300, 400]);
  } finally {
    await browser.close();
  }
});

test('a focus wider and taller than its panel keeps the sideways scroll the shot made', { skip: skipWithoutChromium }, async () => {
  const browser = await launchChromium();
  try {
    const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
    await page.setContent(`<body style="margin:0"><div style="height:1200px"></div>
      <div id="panel" style="height:400px;overflow:auto"><div id="table" style="width:3000px;height:600px;background:red"></div></div>
      <div style="height:1200px"></div></body>`);
    await page.evaluate(() => {
      window.scrollTo(0, 1300);
      document.getElementById('panel')!.scrollLeft = 700;
    });
    const rect = await bringOnScreen(page, '#table');
    assert.strictEqual(await page.locator('#panel').evaluate((panel) => panel.scrollLeft), 700);
    assert.strictEqual(Math.round(rect.y), 150);
  } finally {
    await browser.close();
  }
});

for (const [name, pageStyle] of [
  ['the window', ''],
  ['a full-height app layout', 'height:100vh;overflow:auto'],
] as const) {
  test(`a tall focus out of view in a panel that already shows does not scroll ${name}`, { skip: skipWithoutChromium }, async () => {
    const browser = await launchChromium();
    try {
      const page = await browser.newPage({ viewport: { width: WIDTH, height: HEIGHT } });
      await page.setContent(`<!doctype html><body style="margin:0"><div id="page" style="${pageStyle}"><div style="height:100px"></div>
        <div id="panel" style="height:400px;overflow:auto"><div style="height:900px"></div><div id="tall" style="height:600px;background:red"></div></div>
        <div style="height:1200px"></div></div></body>`);
      await page.evaluate(() => {
        document.addEventListener('scroll', (event) => {
          const area = (event.target as Element).id === 'panel' ? 'panel' : 'page';
          document.body.dataset[area] = String(Number(document.body.dataset[area] ?? 0) + 1);
        }, true);
      });
      const rect = await bringOnScreen(page, '#tall');
      assert.deepStrictEqual([rect.y, rect.h].map(Math.round), [100, 400]);
      const steps = await page.evaluate(() => ({ ...document.body.dataset }));
      assert.ok(Number(steps.panel) > 5, `the panel glides there, in ${steps.panel} steps`);
      assert.ok(Number(steps.page ?? 0) <= 1, `the page moves in ${steps.page} steps`);
    } finally {
      await browser.close();
    }
  });
}
