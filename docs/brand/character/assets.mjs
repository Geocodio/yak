#!/usr/bin/env node
/* Draws every picture of the yak that Yak ships: icons, avatars, logos, share cards, the login video, the sleeping loop and the app artwork.
     node docs/brand/character/assets.mjs            all of them
     node docs/brand/character/assets.mjs --stills   without the video and the sleeping loop
   Needs `npm ci`, the Chromium of Playwright (`npx playwright install chromium`), ffmpeg with libwebp and ImageMagick. */
import { execFileSync } from 'node:child_process';
import { copyFileSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';
import { stand } from './draw.mjs';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../../..'), brand = join(root, 'docs/brand'), scratch = mkdtempSync(join(tmpdir(), 'yak-assets-'));
const PAPER = '#f3efe6', INK = '#2f3a42', PAGE = '#f5f0e8';
const {YAK_VARIATIONS} = globalThis;

/* ---- drawings ---- */
let count = 0;
/** The shapes of a yak without the <svg> around them, with names of its own for its gradients. */
const shapes = drawing => drawing.replace(/^<svg[^>]*>|<\/svg>$/g, '').replace(/yak(?=[a-z-]*["')])/g, `y${++count}`);
/** Without the shadow on the ground: a cropped figure stands on nothing. */
const cropped = (options = {}) => shapes(stand(3, options)).replace(/<ellipse cx="0" cy="-0.3"[^>]*><\/ellipse>/, '');
const standing = (options = {}) => shapes(stand(3.1, options));
const svg = (box, content, attributes = '') => `<svg xmlns="http://www.w3.org/2000/svg" viewBox="${box}"${attributes}>${content}</svg>`;
const FACE = '-30 -74.5 60 60', ROUND = '-36.5 -83 73 73', FULL = '-37 -73.5 74 74';
const face = (box = FACE, background = PAPER, radius = 0) => { const [x, y, width, height] = box.split(' '); return svg(box, `${background ? `<rect x="${x}" y="${y}" width="${width}" height="${height}" rx="${radius * width}" fill="${background}"/>` : ''}${cropped()}`); };
/** The face with its corners cut off, as one file that needs no page around it. */
const tile = () => svg('0 0 60 60', `<defs><clipPath id="tile"><rect width="60" height="60" rx="11.5"/></clipPath></defs><g clip-path="url(#tile)"><rect width="60" height="60" fill="${PAPER}"/><g transform="translate(30 74.5)">${cropped()}</g></g>`, ' width="64" height="64"');
const macTile = () => svg('0 0 1024 1024', `<defs><clipPath id="mac"><rect x="100" y="100" width="824" height="824" rx="185"/></clipPath><filter id="drop" x="-20%" y="-20%" width="140%" height="140%"><feDropShadow dx="0" dy="10" stdDeviation="12" flood-opacity=".28"/></filter></defs><rect x="100" y="100" width="824" height="824" rx="185" fill="${PAPER}" filter="url(#drop)"/><g clip-path="url(#mac)"><g transform="translate(512 1123) scale(13.73)">${cropped()}</g></g>`);
/** One colour for the macOS menu bar, which tints it: the parts are apart by thin gaps, because there is no second colour. */
const menuBar = () => {
  const all = cropped(), one = pattern => all.match(pattern)?.[1] ?? (() => { throw new Error(`The drawing has no ${pattern}`); })();
  const horns = [...all.matchAll(/<path d="(M(?:-15\.10|6\.90)[^"]*)"/g)].map(match => match[1]), cap = one(/<path d="(M-13\.5 -57\.5[^"]*)"/), strands = [...all.matchAll(/<path fill="#ecdfc1" d="([^"]*)"/g)].map(match => match[1]), body = one(/<path d="(M-13 -56[^"]*)" fill="url/);
  const hair = [cap, ...strands].map(d => `<path d="${d}"/>`).join('');
  return svg('-25 -73 50 66', `<defs><mask id="cut" maskUnits="userSpaceOnUse" x="-40" y="-90" width="80" height="100"><path d="${body}" fill="#fff"/><g fill="#000" stroke="#000" stroke-width="5">${hair}</g><rect x="-9.4" y="-25" width="18.8" height="12.4" rx="4" fill="#000"/><g fill="#000" stroke="#000" stroke-width="5">${hair}</g><rect x="-6.6" y="-21.6" width="13.2" height="6.2" rx="2" fill="#fff"/><g fill="#fff">${hair}${horns.map(d => `<path d="${d}"/>`).join('')}</g></mask></defs><rect x="-40" y="-90" width="80" height="100" mask="url(#cut)"/>`);
};
const UFO = readFileSync(join(brand, 'character/ufo.svg'), 'utf8');
const wordmark = () => readFileSync(join(brand, 'logo/logo-horizontal.svg'), 'utf8').match(/<path d="[^"]*" fill="#2f3a42"\/>(?=<\/svg>)/)[0];
const card = tagline => svg('0 0 1200 630', `<rect width="1200" height="630" fill="${PAPER}"/><g transform="translate(330 548) scale(6)">${standing()}</g><g transform="translate(330 340) scale(1.9)">${wordmark()}</g>${tagline.map((line, i) => `<text x="600" y="${438 + i * 44}" font-family="JetBrains Mono" font-weight="800" font-size="29" fill="${INK}">${line}</text>`).join('')}`);
const picture = () => {
  const sign = (label, fill, y) => `<g transform="translate(150 ${y})"><path d="M8 0H196L232 41L196 82H8A8 8 0 0 1 0 74V8A8 8 0 0 1 8 0Z" fill="${fill}"/><text x="28" y="53" font-size="34" font-weight="700" fill="#fff">${label}</text></g>`;
  const arrow = (x, y, length) => `<path d="M${x} ${y}H${x + length}M${x + length - 20} ${y - 20}L${x + length} ${y}L${x + length - 20} ${y + 20}" fill="none" stroke="#6c8aa3" stroke-width="9" stroke-linecap="round" stroke-linejoin="round"/>`;
  return svg('0 0 1408 768', `<rect width="1408" height="768" rx="28" fill="${PAPER}"/><g font-family="JetBrains Mono">${sign('Slack', '#6f8a50', 218)}${sign('Linear', '#6c8aa3', 332)}${sign('Sentry', '#c4643a', 446)}${arrow(430, 373, 84)}${arrow(894, 373, 84)}<g transform="translate(704 640) scale(6.4)">${standing(YAK_VARIATIONS.laptop)}</g><g transform="translate(1036 232)"><rect width="224" height="284" rx="20" fill="#fff" stroke="#ddd6c8" stroke-width="6"/><text x="30" y="72" font-size="46" font-weight="800" fill="${INK}">PR</text><path d="M34 118H190M34 156H150M34 194H174" stroke="#7f9cb4" stroke-width="14" stroke-linecap="round"/><path d="M36 238L50 252L78 222" fill="none" stroke="#6f8a50" stroke-width="12" stroke-linecap="round" stroke-linejoin="round"/></g></g>`);
};

/* ---- the same drawing for the product's own code ---- */
function artwork() {
  const rounded = markup => markup.replace(/<g><\/g>|<g opacity="0\.00">[\s\S]*?(?=<g><\/g><g fill="#3f5a72")/g, '').replace(/ transform="(translate\(0 0\.00\)|rotate\(0\.00[^)]*\)|translate\(0 0\.00\) rotate\(0\.00\) scale\(1\.0000 1\.0000\))"/g, '').replace(/<circle fill="[^"]*" r="0\.00"[^>]*><\/circle>|<path d="M-3 -3H3[^>]*><\/path>/g, '').replaceAll(/y\d+(?=[a-z][")])/g, 'yak-mark-');
  const flat = [];
  for (const [, tag, attributes] of cropped().replace(/<defs>[\s\S]*?<\/defs>/, '').replace(/<g opacity="0\.00">[\s\S]*?(?=<g><\/g><g fill="#3f5a72")/, '').replace(/<g fill="#3f5a72"[\s\S]*?<\/g><\/g>/, '').matchAll(/<(path|rect|ellipse) ([^>]*)><\/\1>/g)) {
    const attrs = Object.fromEntries([...attributes.matchAll(/([a-z-]+)="([^"]*)"/g)].map(([, name, value]) => [name, value]));
    if (attrs.d?.startsWith('M-3 -3H3') || attrs.fill === '#48627a') continue;
    const solid = {b: '#7f9cb4', c: '#efe4c9', l: '#c4643a', r: '#7f9a5e', m: '#e3976b'}[attrs.fill?.match(/url\(#y\d+([a-z])\)/)?.[1]]; if (solid) attrs.fill = solid;
    if (attrs.transform && !/[1-9]/.test(attrs.transform.replace(/-?18 -28\.4/, ''))) delete attrs.transform;
    flat.push({tag, attrs});
  }
  writeFileSync(join(root, 'resources/js/components/brand/markArtwork.ts'), `import type { BrandMark } from '@geocodio/console-ui';

/*
 * The Yak, drawn by docs/brand/character/assets.mjs from docs/brand/character/yak.js. Do not edit it here.
 * The markup is static, trusted brand artwork, so it is injected as-is and stays crisp at any size.
 */
export const MARK_VIEW_BOX = '${FULL}';
export const MARK_FACE_VIEW_BOX = '${FACE}';
export const MARK_MARKUP = \`${rounded(shapes(stand(3)))}\`;

/** The same head in flat colours, for the favicon: a brand mark has no gradients. */
export const MARK_SHAPES: BrandMark['shapes'] = ${JSON.stringify(flat, null, 4).replace(/\{\n\s+"tag": "(\w+)",\n\s+"attrs": \{([\s\S]*?)\n\s+\}\n\s+\}/g, (_, tag, attrs) => `{ tag: '${tag}', attrs: {${attrs.replace(/\s*\n\s*/g, ' ').replace(/"([a-z]+)":/g, '$1:').replace(/"/g, "'")} } }`)};
`);
}

/* ---- pictures ---- */
const browser = await chromium.launch(), font = readFileSync(join(brand, 'source/JetBrainsMono-ExtraBold.ttf')).toString('base64');
async function paint(jobs) { // [svg text, path, width, height?, background?]
  const queue = [...jobs];
  await Promise.all(Array.from({length: 6}, async () => {
    const page = await browser.newPage();
    for (let job; (job = queue.shift());) {
      const [source, path, width, height = width, background = 'transparent'] = job; mkdirSync(dirname(path), {recursive: true});
      await page.setViewportSize({width, height}); await page.setContent(`<style>@font-face{font-family:"JetBrains Mono";src:url(data:font/ttf;base64,${font})}body{margin:0;background:${background}}svg{display:block;width:${width}px;height:${height}px}</style>${source}`);
      await page.evaluate(() => document.fonts.ready); await page.screenshot({path, omitBackground: background === 'transparent'});
    }
    await page.close();
  }));
}
const run = (command, args) => execFileSync(command, args, {stdio: ['ignore', 'ignore', 'inherit']});
const at = path => join(root, path);
const write = (path, text) => writeFileSync(at(path), text + '\n');

const icon = tile(), logo = name => { // the wordmark stays; the yak beside it is drawn anew
  const file = join(brand, 'logo', name + '.svg'), before = readFileSync(file, 'utf8'), at = before.indexOf('<g transform='), start = before.indexOf('>', at) + 1;
  let depth = 1, end = start; for (const match of before.slice(start).matchAll(/<g\b|<\/g>/g)) { depth += match[0] === '</g>' ? -1 : 1; if (!depth) { end = start + match.index; break; } }
  const after = before.slice(0, start) + cropped() + before.slice(end); writeFileSync(file, after); return after;
};
const horizontal = logo('logo-horizontal'), onDark = logo('logo-horizontal-on-dark'); logo('logo-stacked'); logo('logo-stacked-on-dark');
artwork();
write('public/favicon.svg', icon); write('docs/brand/favicon/favicon.svg', icon); write('docs/brand/favicon/favicon-transparent.svg', face(FACE, null));
write('docs/brand/mark/mark.svg', svg(FULL, cropped(), ' width="512" height="512"')); write('docs/brand/mark/mark-face.svg', face(FACE, null));

const quick = 'desktop/quick/App/Resources/Assets.xcassets', CALM = standing(), ASLEEP = standing({mood: {asleep: true}}), WALKER = '-60 -100 120 120', MASCOT = '-37.57 -76.5 75.14 80', SLEEP = '-62 -98 124 109.45';
await paint([
  ...[16, 32, 48].map(size => [icon, at(`docs/brand/favicon/favicon-${size}.png`), size]), [icon, at('public/favicon.png'), 64], [icon, at('docs-site/public/favicon.png'), 64],
  [face(), at('public/apple-touch-icon.png'), 180], [face(), at('public/icon-192.png'), 192], [face(), at('public/icon-512.png'), 512], [face('-40 -89 80 80'), at('public/icon-maskable-512.png'), 512],
  [face(ROUND), at('public/bot-avatar.png'), 1024], [face(ROUND, PAPER, .5), at('public/mascot-avatar.png'), 192], [svg(FULL, `<rect x="-37" y="-73.5" width="74" height="74" fill="${INK}"/><g transform="translate(0 -7) scale(.8)">${cropped()}</g>`), at('docs/brand/avatar/avatar-flat-1024.png'), 1024],
  [svg(FULL, cropped()), at('docs/brand/mark/mark-1024.png'), 1024], [horizontal, at('docs/brand/logo/logo-horizontal-1200.png'), 1200, 565], [onDark, at('docs/brand/logo/logo-horizontal-on-dark-1200.png'), 1200, 565],
  [svg(MASCOT, CALM), at('public/mascot.png'), 1024, 1090], [svg(MASCOT, standing({pose: {hornL: -25, hornR: 25, lean: 2, capY: .5}})), at('public/mascot-failed.png'), 1024, 1090], [svg(SLEEP, ASLEEP), at('public/mascot-sleeping.png'), 520, 459], [UFO, at('public/ufo.png'), 1036, 585],
  [card(['Works the issue end to end.', 'Opens a PR for your review.']), at('docs/brand/social-card-1200x630.png'), 1200, 630], [picture(), at('docs/what-yak-does.png'), 1408, 768],
  [macTile(), at('desktop/shell/build/icon.png'), 1024], [svg('-30 -72 60 60', cropped()), at(`${quick}/mascot.imageset/mascot.png`), 256],
  ...[['', 1], ['@2x', 2]].flatMap(([suffix, scale]) => [[menuBar(), at(`${quick}/menubar.imageset/menubar${suffix}.png`), 18 * scale], [svg(WALKER, CALM), at(`${quick}/walker.imageset/walker${suffix}.png`), 120 * scale], [svg(WALKER, ASLEEP), at(`${quick}/sleeping.imageset/sleeping${suffix}.png`), 120 * scale]]),
  [face(), at('ios/Yak/Support/Assets.xcassets/AppIcon.appiconset/AppIcon-1024.png'), 1024, 1024, PAPER], [face('-40 -84.5 80 80', null), at('ios/YakVision/Assets.xcassets/AppIcon.solidimagestack/Front.solidimagestacklayer/Content.imageset/Front.png'), 1024],
]);
run('convert', [16, 32, 48].map(size => at(`docs/brand/favicon/favicon-${size}.png`)).concat(at('public/favicon.ico')));
run('convert', [at('ios/Yak/Support/Assets.xcassets/AppIcon.appiconset/AppIcon-1024.png'), '-alpha', 'off', at('ios/Yak/Support/Assets.xcassets/AppIcon.appiconset/AppIcon-1024.png')]);
for (const [from, to] of [...['favicon.ico', 'apple-touch-icon.png', 'icon-192.png', 'icon-512.png', 'icon-maskable-512.png'].map(name => [`public/${name}`, `docs/brand/favicon/${name}`]), ['public/bot-avatar.png', 'docs/brand/avatar/avatar-face-paper-1024.png'], ['public/mascot.png', 'docs/mascot.png'], ['public/mascot.png', 'docs-site/src/assets/mascot.png'], ['docs/brand/social-card-1200x630.png', 'docs-site/public/og-image.png'], ['desktop/shell/build/icon.png', `${quick}/AppIcon.appiconset/icon-512@2x.png`]]) copyFileSync(at(from), at(to));

if (!process.argv.includes('--stills')) {
  /** Every frame of a yak that changes its pose at set moments. */
  const film = (name, seconds, rate, box, [width, height], background, beats, options = {}) => {
    const frames = []; let yak; const holder = globalThis.document.createElementNS('', 'svg');
    yak = new globalThis.Yak(holder); yak.wake = () => {}; yak.dress(options.parts ?? []); yak.pose({}); yak.mood(options.mood ?? {}); yak.advance(options.from ?? 3);
    const waiting = [...beats];
    for (let i = 0; i < Math.round(seconds * rate); i++) { while (waiting[0]?.[0] <= i / rate) yak.pose(waiting.shift()[1]); yak.slots.face.setAttribute('opacity', yak.springs.capY.at > -3 ? 0 : 1); /* glasses would show between the strands */ frames.push([svg(box, shapes(String(holder))), join(scratch, `${name}-${String(i).padStart(4, '0')}.png`), width, height, background]); yak.advance(1 / rate); }
    return frames;
  };
  const glasses = YAK_VARIATIONS.sunglasses, up = {...glasses.pose, armL: 0, armR: 0};
  await paint([
    ...film('login', 5, 30, '-102.2 -108 204.4 115', [1280, 720], PAGE, [[.35, {capY: .5, squash: 1.09}], [.55, up], [3.1, {}]], {parts: glasses.parts}),
    // The breath and the letters both take 3.6 seconds, so the end meets the start.
    ...film('sleep', 3.6, 15, SLEEP, [520, 459], 'transparent', [], {mood: {asleep: true}, from: 7.2}),
  ]);
  run('ffmpeg', ['-v', 'error', '-y', '-framerate', '30', '-i', join(scratch, 'login-%04d.png'), '-c:v', 'libx264', '-preset', 'veryslow', '-crf', '17', '-pix_fmt', 'yuv420p', '-movflags', '+faststart', '-an', at('public/videos/yak-sunglasses.mp4')]);
  run('ffmpeg', ['-v', 'error', '-y', '-i', join(scratch, 'login-0000.png'), '-q:v', '3', at('public/videos/yak-sunglasses-poster.jpg')]);
  run('ffmpeg', ['-v', 'error', '-y', '-framerate', '15', '-i', join(scratch, 'sleep-%04d.png'), '-c:v', 'libwebp_anim', '-loop', '0', '-quality', '82', '-an', at('public/mascot-sleeping.webp')]);
}
await browser.close(); rmSync(scratch, {recursive: true});
