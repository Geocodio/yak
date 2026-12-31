/* The yak that keeps the conversation: one drawing, moved by springs.
   mood({...}) says how it is, play(name) does one move, look(x, y) turns its eyes. Nothing runs while it stands still. */
const Yak = (() => {
  const NS = 'http://www.w3.org/2000/svg', calm = matchMedia('(prefers-reduced-motion: reduce)');
  const make = (tag, attributes, parent) => { const e = document.createElementNS(NS, tag); for (const k in attributes) e.setAttribute(k, attributes[k]); parent?.append(e); return e; };
  const clamp = (n, low, high) => Math.min(high, Math.max(low, n)), f = n => n.toFixed(2);
  const HORN = {left: 'M-15.10,-46.90 L-15.65,-47.58 L-16.19,-48.27 L-16.70,-48.95 L-17.19,-49.63 L-17.67,-50.32 L-18.12,-51.00 L-18.56,-51.68 L-18.97,-52.36 L-19.37,-53.04 L-19.74,-53.72 L-20.10,-54.40 L-20.43,-55.08 L-20.75,-55.75 L-21.04,-56.43 L-21.31,-57.11 L-21.56,-57.78 L-21.79,-58.46 L-22.00,-59.13 L-22.18,-59.80 L-22.34,-60.47 L-22.48,-61.14 L-22.60,-61.80 L-22.69,-62.46 L-22.76,-63.12 L-22.81,-63.77 L-22.84,-64.42 L-22.84,-65.06 L-22.81,-65.70 L-22.77,-66.33 L-22.70,-66.96 L-22.61,-67.58 L-22.49,-68.19 C-22.25,-72.17 -16.26,-71.80 -16.51,-67.81 L-16.44,-67.42 L-16.35,-67.03 L-16.25,-66.65 L-16.14,-66.27 L-16.01,-65.89 L-15.87,-65.51 L-15.72,-65.13 L-15.55,-64.76 L-15.37,-64.38 L-15.17,-64.01 L-14.96,-63.63 L-14.74,-63.25 L-14.50,-62.87 L-14.24,-62.49 L-13.97,-62.10 L-13.69,-61.72 L-13.39,-61.33 L-13.07,-60.94 L-12.74,-60.54 L-12.40,-60.14 L-12.03,-59.74 L-11.65,-59.34 L-11.25,-58.93 L-10.84,-58.52 L-10.41,-58.10 L-9.96,-57.68 L-9.49,-57.26 L-9.01,-56.84 L-8.51,-56.41 L-7.99,-55.97 L-7.45,-55.54 L-6.90,-55.10 Z', right: 'M6.90,-55.10 L7.45,-55.54 L7.99,-55.97 L8.51,-56.41 L9.01,-56.84 L9.49,-57.26 L9.96,-57.68 L10.41,-58.10 L10.84,-58.52 L11.25,-58.93 L11.65,-59.34 L12.03,-59.74 L12.40,-60.14 L12.74,-60.54 L13.07,-60.94 L13.39,-61.33 L13.69,-61.72 L13.97,-62.10 L14.24,-62.49 L14.50,-62.87 L14.74,-63.25 L14.96,-63.63 L15.17,-64.01 L15.37,-64.38 L15.55,-64.76 L15.72,-65.13 L15.87,-65.51 L16.01,-65.89 L16.14,-66.27 L16.25,-66.65 L16.35,-67.03 L16.44,-67.42 L16.51,-67.81 C16.26,-71.80 22.25,-72.17 22.49,-68.19 L22.61,-67.58 L22.70,-66.96 L22.77,-66.33 L22.81,-65.70 L22.84,-65.06 L22.84,-64.42 L22.81,-63.77 L22.76,-63.12 L22.69,-62.46 L22.60,-61.80 L22.48,-61.14 L22.34,-60.47 L22.18,-59.80 L22.00,-59.13 L21.79,-58.46 L21.56,-57.78 L21.31,-57.11 L21.04,-56.43 L20.75,-55.75 L20.43,-55.08 L20.10,-54.40 L19.74,-53.72 L19.37,-53.04 L18.97,-52.36 L18.56,-51.68 L18.12,-51.00 L17.67,-50.32 L17.19,-49.63 L16.70,-48.95 L16.19,-48.27 L15.65,-47.58 L15.10,-46.90 Z'};
  // Every colour of the yak: light, base, deep. Nothing is ever drawn in another colour.
  const COLOURS = {
    slate: ['#8ba7be', '#7f9cb4', '#6c8aa3'], cream: ['#f6eed9', '#efe4c9', '#d6c6a0'], rust: ['#d97a4e', '#c4643a', '#b25730'], sage: ['#95b271', '#7f9a5e', '#6f8a50'], peach: ['#f8c7a6', '#e3976b', '#d98a5e'],
    ink: ['#4d6273', '#2f3a42', '#24303a'], paper: ['#ffffff', '#f3efe6', '#ddd6c8'], gold: ['#f3c766', '#e0a63c', '#bd8426'], red: ['#d9594c', '#b93a30', '#972c24']
  };
  const SLOTS = ['back', 'face', 'body', 'cap', 'handL', 'handR', 'front'];
  // Root x, length and rest angle of each strand, as in the brand mark.
  const STRANDS = [[-15, 6.1, 4], [-7.5, 9.1, 9], [0, 6.8, 7], [7.5, 9.6, 9], [15, 6.6, 5]];
  const SPRINGS = { // stiffness, damping
    lean: [70, 9], squash: [330, 13], capY: [210, 15], capR: [150, 11], hornL: [190, 9], hornR: [170, 8.5], armL: [140, 12], armR: [140, 12],
    eye: [1400, 62], smile: [260, 26], lookX: [230, 22], lookY: [230, 22], muzzle: [420, 15], foot: [420, 26], dots: [130, 17], zs: [40, 12]
  };
  let count = 0;

  return class {
    static COLOURS = COLOURS; static SLOTS = SLOTS;
    /** `quiet` is the yak of the interface: only the head, no eyes, no gestures. While it works it rocks, and three dots jump between its horns. The full yak is for illustrations. A `still` one has no breeze between its moves. */
    constructor(svg, {quiet = false, still = false} = {}) {
      this.svg = svg; this.quiet = quiet; this.still = still; this.flags = {}; this.fixed = {}; this.time = 0; this.queue = []; this.crumbs = []; this.gaze = [0, 0]; this.height = 0; this.fall = 0; this.speed = 1; this.waveUntil = this.wideUntil = -1;
      this.springs = {}; for (const k in SPRINGS) this.springs[k] = {at: k === 'squash' || k === 'eye' ? 1 : 0, v: 0, to: 0};
      this.hair = STRANDS.map(([, , rest], i) => ({at: rest, v: 0, stretch: 1, stretchV: 0, k: 135 - i % 2 * 26 + i * 5, c: 7.4 - i % 2}));
      this.build(); this.draw();
      if (quiet) { svg.setAttribute('viewBox', '-25 -74 50 66'); for (const part of [this.shade, this.armL, this.armR, this.footL, this.footR, this.eyes]) part.setAttribute('display', 'none'); }
    }
    build() {
      const id = this.id = 'yak' + ++count, s = this.svg, slot = (name, parent) => { this.slots[name] = make('g', {}, parent); }; this.slots = {}; s.setAttribute('viewBox', '-26 -90 52 90'); s.setAttribute('aria-hidden', 'true');
      s.innerHTML = `<defs>
        <linearGradient id="${id}b" x2="0" y2="1"><stop stop-color="#8ba7be"/><stop offset="1" stop-color="#7492ab"/></linearGradient>
        <linearGradient id="${id}c" x2="0" y2="1"><stop stop-color="#f6eed9"/><stop offset=".75" stop-color="#ecdfc1"/></linearGradient>
        <linearGradient id="${id}l" x2="0" y2="1"><stop stop-color="#d97a4e"/><stop offset="1" stop-color="#b25730"/></linearGradient>
        <linearGradient id="${id}r" x2="0" y2="1"><stop stop-color="#95b271"/><stop offset="1" stop-color="#6f8a50"/></linearGradient>
        <linearGradient id="${id}m" x2="0" y2="1"><stop stop-color="#eca67d"/><stop offset="1" stop-color="#d98a5e"/></linearGradient>
        <clipPath id="${id}k"><path d="M-13 -56H13A5 5 0 0 1 18 -51V-14A5 5 0 0 1 13 -9H-13A5 5 0 0 1 -18 -14V-51A5 5 0 0 1 -13 -56Z"/></clipPath></defs>`;
      this.shade = make('ellipse', {cx: 0, cy: -.3, rx: 18, ry: 1.9, fill: '#1c2730', opacity: .16}, s);
      const all = this.all = make('g', {}, s); slot('back', all); const arm = side => { const g = make('g', {}, all); make('path', {d: `M${18 * side} -28.4L${19.4 * side} -16.4`, stroke: '#66839b', 'stroke-width': 7.8, 'stroke-linecap': 'round'}, g); return g; };
      this.armL = arm(-1); this.armR = arm(1);
      const foot = x => make('rect', {x, y: -15, width: 14, height: 15, rx: 4.2, fill: '#6c8aa3'}, all); this.footL = foot(-16); this.footR = foot(2);
      make('path', {d: 'M-13 -56H13A5 5 0 0 1 18 -51V-14A5 5 0 0 1 13 -9H-13A5 5 0 0 1 -18 -14V-51A5 5 0 0 1 -13 -56Z', fill: `url(#${id}b)`}, all);
      const inside = make('g', {'clip-path': `url(#${id}k)`}, all);
      this.eyes = make('g', {}, inside);
      this.eye = [-8.6, 8.6].map(x => {
        const g = make('g', {}, this.eyes), blush = make('ellipse', {cx: x * 1.36, cy: -27.6, rx: 3, ry: 1.7, fill: '#e3976b', opacity: 0}, this.eyes);
        make('circle', {cx: 0, cy: 0, r: 6.1, fill: '#24303a'}, g); make('path', {d: 'M-4.3 3.4A5.5 5.5 0 0 0 4.3 3.4', fill: 'none', stroke: '#4d6273', 'stroke-width': 1.3, 'stroke-linecap': 'round', opacity: .8}, g);
        const light = make('g', {}, g); make('circle', {cx: .5, cy: -.7, r: 2.35, fill: '#fff'}, light); make('circle', {cx: -2.1, cy: 1.9, r: .95, fill: '#fff', opacity: .75}, light);
        return {g, x, light, blush, happy: make('path', {fill: 'none', stroke: '#fff', 'stroke-width': 2.1, 'stroke-linecap': 'round'}, g)};
      });
      slot('face', inside);
      this.castGroup = make('g', {fill: '#3f5a72', opacity: .34}, inside); make('rect', {x: -21, y: -58, width: 42, height: 23.4}, this.castGroup); this.cast = STRANDS.map(() => make('path', {}, this.castGroup));
      this.muzzle = make('g', {}, all); make('rect', {x: -9.2, y: -25.6, width: 18.4, height: 11, rx: 3.4, fill: '#48627a', opacity: .3}, this.muzzle); make('rect', {x: -9, y: -26, width: 18, height: 10.6, rx: 3.2, fill: `url(#${id}m)`}, this.muzzle);
      make('path', {d: 'M-5.6 -24.4H3.4', stroke: '#f8c7a6', 'stroke-width': 1.2, 'stroke-linecap': 'round', opacity: .85}, this.muzzle); for (const x of [-3.7, 3.7]) make('ellipse', {cx: x, cy: -20.5, rx: 1.35, ry: 1.65, fill: '#59392a'}, this.muzzle);
      this.crumbLayer = make('g', {}, all); slot('body', all);
      const cap = this.cap = make('g', {}, all), horn = (side, fill, shine) => { const g = make('g', {}, cap); make('path', {d: HORN[side], fill}, g); make('path', {d: shine, fill: 'none', stroke: '#fff', 'stroke-width': 1.3, 'stroke-linecap': 'round', opacity: .38}, g); return g; };
      this.hornL = horn('left', `url(#${id}l)`, 'M-20.3 -67.4C-20.4 -63.6 -18.8 -59.7 -16.2 -56'); this.hornR = horn('right', `url(#${id}r)`, 'M18.8 -67C18.6 -63.4 16.4 -59.8 13.4 -56.8');
      this.strands = STRANDS.map(() => make('path', {fill: '#ecdfc1'}, cap));
      make('path', {d: 'M-13.5 -57.5H13.5A6.5 6.5 0 0 1 20 -51V-35.2Q0 -33.6 -20 -35.2V-51A6.5 6.5 0 0 1 -13.5 -57.5Z', fill: `url(#${id}c)`}, cap);
      for (const [x, y, l] of [[-11, -43.5, 7.5], [-3.6, -46, 9.5], [3.9, -44, 8], [11.4, -46.5, 10]]) make('path', {d: `M${x} ${y}q1 ${l / 2} .2 ${l}`, fill: 'none', stroke: '#d6c6a0', 'stroke-width': 1.05, 'stroke-linecap': 'round', opacity: .75}, cap);
      make('path', {d: 'M-15.4 -50.6A4 4 0 0 1 -11.6 -54.2H-2', fill: 'none', stroke: '#fffaf0', 'stroke-width': 1.7, 'stroke-linecap': 'round', opacity: .9}, cap);
      slot('cap', cap); slot('handL', all); slot('handR', all); slot('front', all);
      this.dots = ['#c4643a', '#e3976b', '#7f9a5e'].map(fill => make('circle', {fill, r: 0}, all));
      this.zs = [0, 1, 2].map(() => make('path', {d: 'M-3 -3H3L-3 3H3', fill: 'none', stroke: '#6a879f', 'stroke-width': 1.9, 'stroke-linecap': 'round', 'stroke-linejoin': 'round', opacity: 0}, s));
    }

    /* ---- what others call ---- */
    mood(flags) { const next = JSON.stringify(flags); if (next === this.last) return; this.last = next; this.flags = flags; this.wake(); }
    /** Holds parts of the pose still: {capY: -14.5, armR: 150}. The names are the keys of SPRINGS. */
    pose(fixed) { for (const k in fixed) if (!(k in SPRINGS)) throw new Error(`"${k}" is not a joint. Use: ${Object.keys(SPRINGS).join(', ')}`); this.fixed = fixed; this.wake(); }
    /** Puts things on: [{on: 'cap', svg: '<path d="…" fill="gold~"/>'}]. Colours are names, such as rust, rust.light, rust.deep, or rust~ for the shaded fill. */
    dress(parts = []) {
      for (const name of SLOTS) this.slots[name].innerHTML = '';
      for (const {on, svg} of parts) { if (!this.slots[on]) throw new Error(`"${on}" is not a slot. Use: ${SLOTS.join(', ')}`); this.slots[on].innerHTML += this.paint(svg); }
      this.draw();
    }
    paint(svg) {
      // The colour rule below reads only fill="…" and stroke="…", so every other way to write a colour is refused.
      if (/\bstyle\b|-color\s*=|\b(fill|stroke(-width)?)(\s+=|=(?!"))/i.test(svg)) throw new Error('Write colours as fill="rust" or stroke="ink", and widths as stroke-width="1.2": double quotes, no spaces around =, no style and no stop-color.');
      const used = new Set(), painted = svg.replace(/(fill|stroke)="([^"]*)"/gi, (whole, attribute, value) => {
        if (value === 'none') return whole; const [, name, shade] = value.match(/^([a-z]+)(~|\.light|\.deep)?$/) || [];
        if (!COLOURS[name]) throw new Error(`"${value}" is not a colour of the yak. Use: ${Object.keys(COLOURS).join(', ')}`);
        if (shade === '~' && attribute === 'stroke') throw new Error(`stroke="${value}": a line has one colour. Use ${name}, ${name}.light or ${name}.deep.`);
        if (shade === '~') { used.add(name); return `${attribute}="url(#${this.id}-${name})"`; }
        return `${attribute}="${COLOURS[name][shade === '.light' ? 0 : shade === '.deep' ? 2 : 1]}"`;
      });
      return [...used].map(n => `<linearGradient id="${this.id}-${n}" x2="0" y2="1"><stop stop-color="${COLOURS[n][0]}"/><stop offset="1" stop-color="${COLOURS[n][2]}"/></linearGradient>`).join('') + painted;
    }
    look(x, y) { this.gaze = [x, y]; if (this.isAwake()) this.wake(); }
    play(name) {
      if (calm.matches) return this.wake();
      if (this.quiet) { // a breeze runs through the hair from left to right; the other moves add a small nudge to it
        const s = this.springs, push = {breeze: 62, tap: 110, hop: 90, gulp: 80, shake: 70}[name];
        if (name === 'hop') s.capY.v -= 62; if (name === 'gulp') s.capY.v -= 40; if (name === 'shake') s.capR.v += 60; if (name === 'tap') s.capY.v += 45;
        if (name === 'breeze') { s.hornL.v += 26; s.hornR.v += 20; }
        this.queue = this.hair.map((h, i) => ({at: this.time + i * .075, run: () => { h.v += push; }})); return this.wake();
      }
      const s = this.springs, at = (delay, run) => this.queue.push({at: this.time + delay, run});
      this.queue = [];
      if (name === 'hop') { // crouch, jump with open eyes, land, wave, smile
        this.wideUntil = this.time + .62; at(0, () => { s.squash.v += 2.6; }); at(.11, () => { this.fall = -158; s.squash.v -= 4.4; s.capY.v -= 120; }); at(.3, () => { this.waveUntil = this.time + 1.25; });
      }
      if (name === 'shake') [0, .1, .2, .3, .4].forEach((d, i) => at(d, () => { s.lean.v += (i % 2 ? 1 : -1) * (150 - i * 24); }));
      if (name === 'gulp') { // the cap comes down hard, then it chews
        s.capY.v += 330; s.squash.v += 4.6; this.crumble();
        [.2, .36, .52].forEach((d, i) => at(d, () => { s.muzzle.v += 62 - i * 13; })); at(.74, () => { this.fall = -52; s.squash.v -= 1.2; });
      }
      this.wake();
    }

    /* ---- the machine ---- */
    isAwake() { const m = this.flags; return !this.quiet && (m.near || m.fresh || m.bad || m.up || m.catching); }
    aim() {
      const m = this.flags, t = this.time, s = this.springs, isStill = calm.matches, wave = (speed, phase = 0) => isStill ? 0 : Math.sin(t * speed + phase);
      const to = {lean: 0, squash: 1, capY: 0, capR: 0, hornL: 0, hornR: 0, armL: 0, armR: 0, eye: t < this.blinkUntil ? .06 : 1, smile: 0, lookX: this.gaze[0], lookY: this.gaze[1], muzzle: 0, foot: 0, dots: 0, zs: 0};
      if (m.working) { to.lean = 3.6 * wave(1.9); to.capY = -1 + wave(3.8, .6); to.hornL = 3.5 * wave(3.8, -1); to.hornR = 3.5 * wave(3.8, -1.5); to.foot = Math.max(0, wave(5.7)) ** 2 * 3.4; to.dots = 1; }
      if (m.near) to.capY = -10;
      if (m.up) { to.capY = -14.5; to.lookY = -2.7; to.lookX = .8 * wave(1.1); }
      if (m.fresh) { to.capY = -14.5; to.smile = t < this.wideUntil ? 0 : 1; }
      if (m.bad) Object.assign(to, {capY: -13, capR: -6.5, hornL: -25, hornR: 25, armL: 44, armR: 44, smile: 0});
      if (m.asleep) Object.assign(to, {lean: 2.6, capY: .5, squash: 1 + .022 * wave(1.75), hornL: -14 + wave(1.75), hornR: 14 - wave(1.75), zs: 1, dots: 0});
      if (m.catching) Object.assign(to, {capY: -20, armL: 146, armR: 146, squash: 1.05, smile: 0, dots: 0, lookX: 2.6, lookY: 1.4, lean: 3});
      if (t < this.waveUntil) to.armR = 138 + 24 * Math.sin((this.waveUntil - t) * 17);
      if (this.quiet) { // the hair does the talking
        for (const k in to) to[k] = k === 'squash' || k === 'eye' ? 1 : 0;
        if (m.working) { to.lean = 7 * wave(3.8); to.capY = -2.5 + 2.5 * wave(7.6); to.hornL = 9 * wave(7.6, -1); to.hornR = 9 * wave(7.6, -1.5); to.dots = 1.25; }
        if (m.near || m.up || m.catching) to.capY = -2.2;
        if (m.bad) { to.hornL = -13; to.hornR = 13; }
        if (m.asleep) { to.hornL = -8; to.hornR = 8; }
      }
      Object.assign(to, this.fixed);
      for (const k in to) s[k].to = to[k];
    }
    step(dt) {
      this.time += dt; const due = this.queue.filter(q => q.at <= this.time); this.queue = this.queue.filter(q => q.at > this.time); due.forEach(q => q.run());
      this.aim(); const s = this.springs;
      for (const k in s) { const p = s[k], [stiff, damp] = SPRINGS[k]; p.v += (stiff * (p.to - p.at) - damp * p.v) * dt; p.at += p.v * dt; }
      if (s.capY.at > .8) { s.capY.at = .8; if (s.capY.v > 0) { s.squash.v += s.capY.v * .004; s.capY.v *= -.18; } } // the cap rests on the head
      if (this.fall || this.height < 0) { // a jump falls back under gravity and lands on its feet
        this.fall += 960 * dt; this.height += this.fall * dt;
        if (this.height >= 0) { this.height = 0; s.squash.v += this.fall * .026; s.capY.v += this.fall * .7; this.fall = this.fall > 75 ? -this.fall * .3 : 0; }
      }
      const drop = s.capY.v + this.fall, turn = s.lean.v + s.capR.v;
      this.hair.forEach((h, i) => { // hair hangs down, trails behind a turn and flares when the cap falls
        const side = (i - 2) / 2, wave = this.flags.working ? (this.quiet ? 15 * Math.sin(this.time * 4.6 - i * .9) : 9 * Math.sin(this.time * 4.2 - i * .75)) : 0;
        const to = STRANDS[i][2] - (s.lean.at + s.capR.at) * .85 + wave + clamp(turn * .22, -30, 30) + side * clamp(drop * .15, -16, 42), long = 1 - clamp(drop * .0011, -.2, .3) + (this.quiet && this.flags.working ? .24 * Math.sin(this.time * 4.6 - i * .9 + 1) : 0);
        h.v += (h.k * (to - h.at) - h.c * h.v) * dt; h.at += h.v * dt; h.stretchV += (260 * (long - h.stretch) - 17 * h.stretchV) * dt; h.stretch += h.stretchV * dt;
      });
      this.crumbs = this.crumbs.filter(c => { c.v[1] += 330 * dt; c.x += c.v[0] * dt; c.y += c.v[1] * dt; c.life -= dt; if (c.life <= 0) c.node.remove(); return c.life > 0; });
    }
    crumble() { for (let i = 0; i < 6; i++) { const side = i % 2 ? 1 : -1, node = make('rect', {width: 2.4, height: 1.9, rx: .6, fill: i % 3 ? '#efe4c9' : '#c4643a'}, this.crumbLayer); this.crumbs.push({node, x: side * 7, y: -27, v: [side * (26 + i * 9), -62 - i * 8], life: .5 + i * .03}); } }
    strand(i, x, length, angle) {
      const a = angle * Math.PI / 180, bend = a * .55, tx = x + Math.sin(a) * length, ty = -36.6 + Math.cos(a) * length, mx = x + Math.sin(bend) * length * .5, my = -36.6 + Math.cos(bend) * length * .55, nx = Math.cos(a), ny = -Math.sin(a), r = 2.75;
      return `M${f(x - 5.1)} -37.4Q${f(mx - 4.4)} ${f(my)} ${f(tx - nx * r)} ${f(ty - ny * r)}A${r} ${r} 0 0 0 ${f(tx + nx * r)} ${f(ty + ny * r)}Q${f(mx + 4.4)} ${f(my)} ${f(x + 5.1)} -37.4Z`;
    }
    draw() {
      const s = this.springs, v = k => s[k].at, set = (node, transform) => node.setAttribute('transform', transform), sx = clamp(v('squash'), .78, 1.28);
      set(this.all, `translate(0 ${f(this.height)}) rotate(${f(v('lean'))}) scale(${sx.toFixed(4)} ${(1 / sx).toFixed(4)})`);
      this.shade.setAttribute('rx', f(18 * sx * (1 + this.height * .022))); this.shade.setAttribute('opacity', f(.16 * (1 + this.height * .045)));
      set(this.armL, `rotate(${f(v('armL'))} -18 -28.4)`); set(this.armR, `rotate(${f(-v('armR'))} 18 -28.4)`); set(this.footR, `translate(0 ${f(-v('foot'))})`);
      for (const [name, side] of [['handL', -1], ['handR', 1]]) { // what a hand holds stays upright
        const a = v(side < 0 ? 'armL' : 'armR') * Math.PI / 180; set(this.slots[name], `translate(${f(side * (18 + 1.4 * Math.cos(a) + 12 * Math.sin(a)))} ${f(-28.4 + 12 * Math.cos(a) - 1.4 * Math.sin(a))})`);
      }
      const cap = `translate(0 ${f(v('capY'))}) rotate(${f(v('capR'))} 0 -40)`; set(this.cap, cap); set(this.castGroup, `translate(0 ${f(1.5 - v('capY') * .06)}) ${cap}`);
      set(this.hornL, `rotate(${f(v('hornL'))} -11.5 -52)`); set(this.hornR, `rotate(${f(v('hornR'))} 11.5 -52)`);
      this.hair.forEach((h, i) => { const d = this.strand(i, STRANDS[i][0], STRANDS[i][1] * h.stretch, h.at); this.strands[i].setAttribute('d', d); this.cast[i].setAttribute('d', d); });
      const smile = clamp(v('smile'), 0, 1), open = clamp(v('eye'), .05, 1.1); this.eyes.setAttribute('opacity', f(clamp((-v('capY') - 3) / 3.5, 0, 1)));
      this.eye.forEach(e => {
        set(e.g, `translate(${e.x} -35.4) scale(1 ${f(open)})`); set(e.light, `translate(${f(clamp(v('lookX'), -3, 3))} ${f(clamp(v('lookY'), -3, 3))}) scale(${f(1 - smile)})`);
        const w = 3.5 * smile; e.happy.setAttribute('d', `M${f(-w)} ${f(.9 + .5 * smile)}Q0 ${f(.9 - 5 * smile)} ${f(w)} ${f(.9 + .5 * smile)}`); e.happy.setAttribute('opacity', f(clamp(smile * 3 - .4, 0, 1))); e.blush.setAttribute('opacity', f(smile * .8));
      });
      set(this.muzzle, `translate(0 ${f(v('muzzle') * .8)}) translate(0 -20.5) scale(${f(1 + clamp(v('muzzle'), -2, 3) * .05)} ${f(1 - clamp(v('muzzle'), -2, 3) * .08)}) translate(0 20.5)`);
      const dots = clamp(v('dots'), 0, 1.15); this.dots.forEach((d, i) => { const up = calm.matches ? 0 : Math.max(0, Math.sin(this.time * 6.2 - i * .95)); d.setAttribute('cx', (i - 1) * 7.1); d.setAttribute('cy', f(-63.5 + v('capY') - 6.4 * up - 2 * dots)); d.setAttribute('r', f(Math.max(0, 2.5 * dots * (1 + .14 * up)))); });
      const zs = clamp(v('zs'), 0, 1); this.zs.forEach((z, i) => { const p = calm.matches ? .25 + i * .25 : (this.time / 3.6 + i / 3) % 1; set(z, `translate(${f(3 + 13 * p + 1.6 * Math.sin(p * 7))} ${f(-61 - 25 * p)}) scale(${f(.55 + .75 * p)})`); z.setAttribute('opacity', f(zs * Math.sin(Math.PI * p) * .95)); });
      this.crumbs.forEach(c => { set(c.node, `translate(${f(c.x)} ${f(c.y)}) rotate(${f(c.x * 14)})`); c.node.setAttribute('opacity', f(clamp(c.life * 5, 0, 1))); });
    }
    advance(seconds) { for (let left = seconds; left > 0; left -= 1 / 240) this.step(Math.min(left, 1 / 240)); this.draw(); }
    isSettled() { return !this.flags.working && (this.quiet || !this.flags.asleep && !this.flags.up) && !this.queue.length && !this.crumbs.length && !this.fall && !this.height && this.time > Math.max(this.waveUntil, this.wideUntil, this.blinkUntil || 0) && Object.values(this.springs).every(p => Math.abs(p.v) < .04 && Math.abs(p.to - p.at) < .012) && this.hair.every(h => Math.abs(h.v) < .4); }
    wake() {
      if (calm.matches) { this.aim(); const s = this.springs; for (const k in s) { s[k].at = s[k].to; s[k].v = 0; } this.hair.forEach((h, i) => { h.at = STRANDS[i][2] - (s.lean.at + s.capR.at) * .85; h.stretch = 1; }); return this.draw(); }
      clearTimeout(this.blink); if (this.isRunning) return; this.isRunning = true; let last = performance.now(), nextBlink = this.time + 1.6 + Math.random() * 2;
      const frame = now => {
        if (!this.isRunning) return; const dt = Math.min(.05, (now - last) / 1000) * this.speed; last = now;
        if (this.isAwake() && this.time > nextBlink) { this.blinkUntil = this.time + .085; nextBlink = this.time + 2.2 + Math.random() * 3; }
        this.advance(dt);
        if (this.isSettled()) { this.isRunning = false; if (this.quiet && !this.still && !this.flags.asleep) this.blink = setTimeout(() => { if (this.svg.isConnected) this.play('breeze'); }, 6000 + Math.random() * 7000); if (this.isAwake()) this.blink = setTimeout(() => { this.blinkUntil = this.time + .085; this.wake(); }, 2600 + Math.random() * 2600); return; }
        requestAnimationFrame(frame);
      };
      requestAnimationFrame(frame);
    }
    stop() { this.isRunning = false; clearTimeout(this.blink); }
  };
})();
globalThis.Yak = Yak;
