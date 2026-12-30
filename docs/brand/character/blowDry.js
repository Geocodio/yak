/* The move of the `blow-dry` variation, for as long as Yak itself is updating: the hair streams in the wind, the dryer goes
   off, the yak shakes its hair out, and the dryer comes on again. Needs yak.js and variations.js. */
globalThis.blowDry = yak => {
  const LENGTH = 5.2, OFF = 3.7, SHAKES = [3.95, 4.07, 4.19, 4.31, 4.43], BOUNCE = 4.62;
  // Where the wind leaves the hair: height, length and phase of each streak.
  const STREAKS = [[-46.5, 9, 0], [-40.5, 13, .45], [-27, 10, .8], [-53, 7, .62]];
  const {pose, parts} = globalThis.YAK_VARIATIONS['blow-dry'], {step, draw} = yak, isStill = matchMedia('(prefers-reduced-motion: reduce)').matches;
  let time = 0, wind = 0, tilt = 0;
  yak.dress(parts);
  const streaks = STREAKS.map(() => { const path = document.createElementNS('http://www.w3.org/2000/svg', 'path'); for (const [name, value] of Object.entries({fill: 'none', stroke: globalThis.Yak.COLOURS.slate[0], 'stroke-width': 1.7, 'stroke-linecap': 'round'})) path.setAttribute(name, value); yak.slots.front.append(path); return path; });
  const blown = i => ({angle: -66 - i * 2.5 + 12 * Math.sin(time * 13 - i * 1.25) + 5 * Math.sin(time * 5.3 - i * .6), stretch: 2.75 - i * .24 + .22 * Math.sin(time * 9 - i * 1.4)});

  yak.step = dt => {
    const before = time % LENGTH; time += dt; const now = time % LENGTH, isOn = now < OFF, sweep = Math.sin(time * 2.1);
    wind += ((isOn ? 1 : 0) - wind) * dt * (isOn ? 7 : 11);
    tilt = isOn ? 5 * sweep + .7 * Math.sin(time * 70) * wind : tilt + (16 - tilt) * dt * 6; // the motor hums
    for (const at of SHAKES) if (before < at && now >= at) yak.springs.lean.v += (SHAKES.indexOf(at) % 2 ? 1 : -1) * (230 - SHAKES.indexOf(at) * 30);
    if (before < BOUNCE && now >= BOUNCE) { yak.fall = -58; yak.springs.squash.v -= 1.4; }
    yak.fixed = isOn
      ? {lean: -2.8 + .8 * sweep, capR: -2.2, capY: -.6 + .5 * Math.sin(time * 11), hornL: -7 + 3 * Math.sin(time * 12), hornR: -5 + 2 * Math.sin(time * 12 - 1), armL: 14 + 4 * sweep, armR: 92 + 9 * sweep, squash: 1, foot: 0, dots: 0}
      : {lean: 0, capR: 0, capY: 0, hornL: 0, hornR: 0, armL: 22, armR: 66, squash: 1, foot: 0, dots: 0};
    step.call(yak, dt);
    yak.hair.forEach((h, i) => { const to = blown(i); h.v += (620 * (to.angle - h.at) - 14 * h.v) * wind * dt; h.stretchV += 700 * (to.stretch - h.stretch) * wind * dt; });
  };
  yak.draw = () => {
    draw.call(yak);
    yak.slots.handR.setAttribute('transform', `${yak.slots.handR.attributes?.transform?.value ?? yak.slots.handR.attributes?.transform} rotate(${tilt.toFixed(2)})`);
    streaks.forEach((streak, i) => {
      const [y, length, phase] = STREAKS[i], at = (time * 1.5 + phase) % 1, x = -27 - 12 * at;
      streak.setAttribute('d', `M${x.toFixed(2)} ${y}q${(-length / 4).toFixed(2)} ${(-1.1 * Math.cos(time * 5 + i)).toFixed(2)} ${(-length / 2).toFixed(2)} 0t${(-length / 2).toFixed(2)} 0`);
      streak.setAttribute('opacity', (wind * Math.sin(Math.PI * at) * .9).toFixed(2));
    });
  };

  yak.mood({working: true});
  if (isStill) { // the pose in mid-wind, without the movement
    yak.fixed = {...pose, dots: 0}; yak.wake(); time = .3; wind = 1;
    yak.hair.forEach((h, i) => { const to = blown(i); h.at = to.angle; h.stretch = to.stretch; }); yak.draw();
  }
};
