#!/usr/bin/env node
/* Writes the land that Yak stands in: ridge lines from summed noise, and the colors of each time of day.
     node docs/brand/land.mjs
   The web app, the preview waiting page and the iPhone app all draw from this one file, so the land is the same everywhere. */
import { writeFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const span = 1600, step = 2, root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const noise = (cell, seed) => { const value = Math.sin(cell * 127.1 + seed * 311.7) * 43758.5453; return value - Math.floor(value); };
/** One ridge line that ends where it starts: seven layers of noise, each with twice the detail of the one before. */
const line = (seed, cells, roughness) => Array.from({ length: span / step }, (_, index) => {
    let height = 0, share = 1, total = 0;
    for (let octave = 0; octave < 7; octave++) {
        const count = cells << octave, place = index * step / span * count, cell = Math.floor(place), between = place - cell;
        height += share * (noise(cell % count, seed + octave) * (1 - between) + noise((cell + 1) % count, seed + octave) * between);
        total += share;
        share *= roughness;
    }
    return Math.round(height / total * 999);
});

const land = {
    span, step,
    hours: { morning: 5, day: 10, evening: 17, night: 21 },
    // From far to near. `base` is how far below the summit it starts, `pace` how fast it passes by.
    ridges: [
        { base: 6, height: 330, pace: 0.16, heights: line(3, 10, 0.47) },
        { base: 34, height: 262, pace: 0.3, heights: line(11, 11, 0.47) },
        { base: 58, height: 196, pace: 0.52, heights: line(23, 13, 0.48) },
        { base: 84, height: 132, pace: 0.85, heights: line(37, 14, 0.5) },
    ],
    front: line(51, 20, 0.52),
    // `sunAt` is the place of the sun or the moon from the summit, `stars` how bright the stars are.
    palettes: {
        morning: { sky: ['#5d6c8c', '#c09ba0', '#ecd0b8'], sun: '#fbe6c8', ridges: ['#b7a5b0', '#938a9f', '#6c6d87', '#495169'], front: '#2a3347', sunAt: [-112, -112], stars: 0 },
        day: { sky: ['#587c94', '#a5bdc9', '#e3e5df'], sun: '#f9f6ec', ridges: ['#8fa8b5', '#76919f', '#5f7988', '#425b6a'], front: '#263a46', sunAt: [-104, -232], stars: 0 },
        evening: { sky: ['#29334f', '#85586b', '#dc9c72'], sun: '#f6cf90', ridges: ['#936f80', '#6e5872', '#4f4761', '#36364d'], front: '#1f2338', sunAt: [-118, -96], stars: 0.22 },
        night: { sky: ['#070c12', '#122130', '#2b4357'], sun: '#ebe6d6', ridges: ['#293e50', '#1f3241', '#172733', '#111d27'], front: '#0b131a', sunAt: [-104, -226], stars: 0.9 },
    },
};

writeFileSync(resolve(root, 'resources/js/land/land.json'), JSON.stringify(land, null, 1).replace(/\[\s+([^[\]{}]+?)\s+\]/g, (_, list) => `[${list.replace(/\s+/g, ' ')}]`) + '\n');
