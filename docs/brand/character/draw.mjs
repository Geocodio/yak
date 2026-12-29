#!/usr/bin/env node
/* Draws the yak as SVG files, without a browser.
     node draw.mjs all out/              every variation and every mood
     node draw.mjs hard-hat out/         one of them
     node draw.mjs sheet out/            a page with every variation: two sizes, light and dark, with the frame
     node draw.mjs film hop out/         one move, frame by frame (hop, shake or gulp)
     node draw.mjs check                 is the base yak still the same, and does every variation follow the rules? */
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
class Element { // just enough of a page for yak.js
  constructor(tag) { this.tag = tag; this.attributes = {}; this.children = []; this.innerHTML = ''; }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  append(...nodes) { nodes.forEach(n => { n.parent = this; this.children.push(n); }); }
  remove() { this.parent.children = this.parent.children.filter(n => n !== this); }
  toString() { return `<${this.tag}${Object.entries(this.attributes).map(([k, v]) => ` ${k}="${v}"`).join('')}>${this.innerHTML}${this.children.join('')}</${this.tag}>`; }
}
globalThis.document = {createElementNS: (_, tag) => new Element(tag)};
globalThis.matchMedia = () => ({matches: false});
globalThis.requestAnimationFrame = () => 0;
await import('./yak.js'); await import('./variations.js');
const {Yak, YAK_VARIATIONS} = globalThis;

const MOODS = {calm: {}, curious: {near: true}, ponders: {working: true}, 'has-something': {fresh: true}, 'needs-you': {bad: true}, sleeps: {asleep: true}, 'looks-up': {up: true}};
const FRAME = '-50 -106 100 112'; // room for hats, raised arms and things in hands

export function stand(seconds, {mood = {}, pose = {}, parts = [], move, quiet = false} = {}) {
  const svg = new Element('svg'), yak = new Yak(svg, {quiet});
  yak.wake = () => {}; yak.dress(parts); yak.pose(pose); yak.mood(mood); if (move) yak.play(move);
  yak.advance(seconds); svg.setAttribute('viewBox', FRAME); svg.setAttribute('xmlns', 'http://www.w3.org/2000/svg'); svg.setAttribute('width', 400); svg.setAttribute('height', 448);
  return String(svg).replace(/yak\d+/g, 'yak');
}
const drawing = name => { if (name in YAK_VARIATIONS) return stand(3, YAK_VARIATIONS[name]); if (name in MOODS) return stand(3.1, {mood: MOODS[name]}); throw new Error(`There is no "${name}". Use: ${[...Object.keys(MOODS), ...Object.keys(YAK_VARIATIONS)].join(', ')}`); };
const save = (folder, name, svg) => { mkdirSync(folder, {recursive: true}); writeFileSync(join(folder, name + '.svg'), svg); console.log(join(folder, name + '.svg')); };

const [command, ...rest] = process.argv[1] === fileURLToPath(import.meta.url) ? process.argv.slice(2) : ['imported'];
if (command === 'imported') { // assets.mjs uses stand()
} else if (command === 'check') {
  const reference = join(here, 'reference'), problems = [];
  for (const name of Object.keys(MOODS)) {
    const file = join(reference, name + '.svg');
    if (!existsSync(file)) save(reference, name, drawing(name)); else if (readFileSync(file, 'utf8') !== drawing(name)) problems.push(`${name} no longer looks like the reference. If you meant to change the base yak, delete ${file} and run the check again.`);
  }
  for (const [name, v] of Object.entries(YAK_VARIATIONS)) {
    try { stand(3, v); } catch (error) { problems.push(`${name}: ${error.message}`); }
    if (v.parts.length > 2) problems.push(`${name}: use one thing, two at most.`);
    if (v.parts.some(p => p.on === 'face') && !(v.pose.capY <= -10)) problems.push(`${name}: something on the face needs a lifted cap (capY -10 or lower).`);
    for (const p of v.parts) for (const [, width] of p.svg.matchAll(/stroke-width="([\d.]+)"/g)) if (+width < 1) problems.push(`${name}: a line of ${width} disappears at small size. Use 1 or more.`);
  }
  console.log(problems.length ? problems.join('\n') : `All good: ${Object.keys(MOODS).length} moods and ${Object.keys(YAK_VARIATIONS).length} variations.`); process.exitCode = problems.length ? 1 : 0;
} else if (command === 'sheet') {
  const [folder = 'out'] = rest, one = (name, i, tone) => `<figure><div class="big">${drawing(name).replaceAll('yak', `${tone}${i}`)}</div><div class="small">${drawing(name).replaceAll('yak', `${tone}s${i}`)}</div><figcaption>${name}</figcaption></figure>`;
  const names = ['calm', ...Object.keys(YAK_VARIATIONS)], row = tone => `<section class="${tone}">${names.map((name, i) => one(name, i, tone)).join('')}</section>`;
  mkdirSync(folder, {recursive: true}); const file = join(folder, 'sheet.html');
  writeFileSync(file, `<!doctype html><meta charset="utf-8"><title>Yak sheet</title><style>body{margin:0;font:13px system-ui;text-align:center}section{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:18px;padding:24px}.light{background:#f6f2ea;color:#5d6169}.dark{background:#17181b;color:#a3a8b0}figure{margin:0}.big svg{width:100%;height:auto;outline:1px dashed color-mix(in srgb,currentColor 35%,transparent)}.small svg{width:70px;height:auto}</style>${row('light')}${row('dark')}`); console.log(file);
} else if (command === 'film') {
  const [move, folder = 'out'] = rest, mood = {hop: {fresh: true}, shake: {bad: true}, gulp: {working: true}}[move]; if (!mood) throw new Error('Use: film hop, film shake or film gulp');
  [0, .08, .16, .24, .32, .42, .52, .64, .8, 1, 1.3, 1.8].forEach((t, i) => save(folder, `${move}-${String(i + 1).padStart(2, '0')}`, stand(t || .001, {mood, move})));
} else if (command) { const folder = rest[0] ?? 'out'; (command === 'all' ? [...Object.keys(MOODS), ...Object.keys(YAK_VARIATIONS)] : [command]).forEach(name => save(folder, name, drawing(name))); }
else console.log(readFileSync(fileURLToPath(import.meta.url), 'utf8').match(/\/\*([\s\S]*?)\*\//)[1].trim());
