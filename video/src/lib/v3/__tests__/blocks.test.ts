import { describe, expect, it } from 'vitest';
import {
  TIMING,
  buildBlocks,
  clipSegments,
  holdSeconds,
  outputSeconds,
  playedSeconds,
  readingSeconds,
  sourceSeconds,
} from '../blocks';
import type { Block, ShotBlock, SummaryBlock } from '../blocks';
import type { Manifest, Script, Voiceover } from '../types';
import { BROWSER_BAR_HEIGHT, framing, isDarkWindow } from '../types';

const FPS = 30;

function shotBlocks(blocks: Block[]): ShotBlock[] {
  return blocks.filter((candidate): candidate is ShotBlock => candidate.kind === 'shot');
}

function firstShot(blocks: Block[]): ShotBlock {
  const [block] = shotBlocks(blocks);
  if (!block) throw new Error('no shot block');
  return block;
}

function summary(blocks: Block[]): SummaryBlock {
  const block = blocks[blocks.length - 1];
  if (block?.kind !== 'summary') throw new Error('no summary block');
  return block;
}

function script(overrides: Partial<Script> = {}): Script {
  return {
    version: 3,
    task: { id: 1, repo: 'acme/site', pr: 42 },
    title: 'A title',
    summary: ['One', 'Two'],
    outro: 'Not shown: the email.',
    shots: [
      { id: 'a', chapter: 'First', say: 'Shot a.' },
      { id: 'b', chapter: 'First', say: 'Shot b.' },
      { id: 'c', chapter: 'Second', say: 'Shot c.' },
    ],
    ...overrides,
  };
}

function manifest(overrides: Partial<Manifest> = {}): Manifest {
  return {
    version: 3,
    width: 1440,
    height: 900,
    shots: [
      { id: 'a', clip: 'shots/a.webm', start: 0, end: 3, rect: { x: 100, y: 100, w: 300, h: 80 }, url: 'http://local/a' },
      { id: 'b', clip: 'shots/b.webm', start: 0, end: 3, rect: null, url: 'http://local/b' },
      { id: 'c', clip: 'shots/c.webm', start: 0, end: 3, rect: null, url: 'http://local/c' },
    ],
    ...overrides,
  };
}

function build(s: Script, m: Manifest, voiceover: Voiceover = null) {
  return buildBlocks({ script: s, manifest: m, voiceover, fps: FPS });
}

describe('structure', () => {
  it('is the shots then a recap, with no title or chapter cards', () => {
    const { blocks } = build(script(), manifest());
    expect(blocks.map((b) => b.kind)).toEqual(['shot', 'shot', 'shot', 'summary']);
  });

  it('opens straight on the first shot and crossfades every later block', () => {
    const { blocks } = build(script(), manifest());
    expect(blocks[0].startFrame).toBe(0);
    expect(blocks[0].transitionInSeconds).toBe(0);
    for (const block of blocks.slice(1)) {
      expect(block.transitionInSeconds).toBe(TIMING.crossfadeSeconds);
    }
  });

  it('lays blocks out back to back with no gaps', () => {
    const { blocks, durationInFrames } = build(script(), manifest());
    for (let i = 1; i < blocks.length; i += 1) {
      expect(blocks[i].startFrame).toBe(blocks[i - 1].startFrame + blocks[i - 1].durationInFrames);
    }
    const last = blocks[blocks.length - 1];
    expect(durationInFrames).toBe(last.startFrame + last.durationInFrames + Math.round(TIMING.fadeOutSeconds * FPS));
  });

  it('reports composition dimensions with the browser bar added', () => {
    const timeline = build(script(), manifest());
    expect(timeline.width).toBe(1440);
    expect(timeline.height).toBe(900 + BROWSER_BAR_HEIGHT);
  });

  it('skips script shots with no manifest entry', () => {
    const m = manifest();
    m.shots = m.shots.filter((s) => s.id !== 'b');
    expect(shotBlocks(build(script(), m).blocks).map((b) => b.id)).toEqual(['a', 'c']);
  });
});

describe('shot timing', () => {
  it('is the action plus a hold on the result', () => {
    const m = manifest();
    m.shots = m.shots.map((s) => ({ ...s, start: 3, end: 6 }));
    const block = shotBlocks(build(script(), m).blocks)[1];
    expect(block.playSeconds).toBeCloseTo(3, 6);
    expect(block.holdSeconds).toBeCloseTo(TIMING.shot.holdMin, 1);
    expect(block.durationSeconds).toBeCloseTo(TIMING.crossfadeSeconds + 3 + TIMING.shot.holdMin, 1);
  });

  it('lingers on the last shot before the recap', () => {
    const m = manifest();
    m.shots = m.shots.map((s) => ({ ...s, end: 6 }));
    const shots = shotBlocks(build(script(), m).blocks);
    expect(shots[2].holdSeconds).toBeCloseTo(shots[1].holdSeconds + TIMING.shot.finalHold, 1);
  });

  it('holds a focused shot long enough for the camera to settle', () => {
    const m = manifest();
    m.shots = m.shots.map((s) => ({ ...s, end: 6 }));
    expect(firstShot(build(script(), m).blocks).holdSeconds).toBeCloseTo(TIMING.shot.focusHoldMin, 1);
  });

  it('holds longer when the caption still needs reading time, up to 2.9 s', () => {
    const say = Array.from({ length: 6 }, () => 'word').join(' ');
    expect(holdSeconds(say, 0.5, null)).toBeCloseTo(readingSeconds(say) - 0.5, 6);
    expect(holdSeconds(`${say} ${say}`, 0, null)).toBe(TIMING.shot.holdMax);
    expect(holdSeconds('Hi.', 10, null)).toBe(TIMING.shot.holdMin);
  });

  it('stretches to fit the voiceover line', () => {
    const { blocks } = build(script(), manifest(), { b: { file: 'vo/b.mp3', durationSeconds: 6 } });
    const block = shotBlocks(blocks)[1];
    expect(block.durationSeconds).toBeCloseTo(
      TIMING.crossfadeSeconds + TIMING.shot.voiceoverLead + 6 + TIMING.shot.voiceoverPad,
      1,
    );
    expect(block.voiceover).toEqual({ file: 'vo/b.mp3', startSeconds: TIMING.crossfadeSeconds + TIMING.shot.voiceoverLead });
  });

  it('plays idle stretches sped up', () => {
    const m = manifest();
    m.shots[1] = { ...m.shots[1], start: 0, end: 4, gaps: [[1, 3]] };
    const block = shotBlocks(build(script(), m).blocks)[1];
    // 2 s of gap at 3x is 0.67 s: 1 + 0.67 + 1.
    expect(block.playSeconds).toBeCloseTo(2 + 2 / 3, 3);
  });

  it('falls back to the manifest-level clip and then to a conventional path', () => {
    const one = build(
      script({ shots: [{ id: 'a', chapter: 'First', say: 'Hi.' }] }),
      manifest({ clip: 'footage.webm', shots: [{ id: 'a', start: 0, end: 1, rect: null, url: 'http://local/a' }] }),
    );
    expect(firstShot(one.blocks).clip).toBe('footage.webm');

    const two = build(
      script({ shots: [{ id: 'a', chapter: 'First', say: 'Hi.' }] }),
      manifest({ shots: [{ id: 'a', start: 0, end: 1, rect: null, url: 'http://local/a' }] }),
    );
    expect(firstShot(two.blocks).clip).toBe('shots/a.webm');
  });
});

describe('shots that carry on one take', () => {
  it('runs straight on with no crossfade, and the shot before zooms back out first', () => {
    const m = manifest();
    m.shots = m.shots.map((shot) => ({ ...shot, end: 6 }));
    m.shots[1] = { ...m.shots[1], joined: true };
    const [a, b, c] = shotBlocks(build(script(), m).blocks);
    expect(a.runsOn).toBe(true);
    expect(b.transitionInSeconds).toBe(0);
    expect(c.transitionInSeconds).toBe(TIMING.crossfadeSeconds);
    expect(b.runsOn).toBe(false);
    // a has a focus, so its hold also covers zooming back out.
    expect(a.holdSeconds).toBeCloseTo(TIMING.shot.focusHoldMin + TIMING.zoomSeconds, 1);
  });

  it('adds no zoom-out time to a shot with nothing to zoom onto', () => {
    expect(holdSeconds('Hi.', 5, null, true)).toBe(TIMING.shot.holdMin);
  });
});

describe('minimum length', () => {
  it('stretches the holds of a short cut to 10 s', () => {
    const one = script({ shots: [{ id: 'b', chapter: 'First', say: 'Shot b.' }] });
    const timeline = build(one, manifest());
    expect(timeline.durationSeconds).toBeCloseTo(TIMING.minimumCutSeconds, 1);
    expect(firstShot(timeline.blocks).holdSeconds).toBeGreaterThan(TIMING.shot.holdMax);
  });

  it('leaves a cut that is long enough alone', () => {
    const m = manifest();
    m.shots = m.shots.map((s) => ({ ...s, end: 6 }));
    expect(shotBlocks(build(script(), m).blocks)[1].holdSeconds).toBeCloseTo(TIMING.shot.holdMin, 1);
  });
});

describe('clip segments', () => {
  it('plays a gap at 3x, faster when it is long, never past 8x', () => {
    expect(clipSegments(0, 2, [[0.5, 1]])).toEqual([
      { outStart: 0, srcStart: 0, srcEnd: 0.5, speed: 1 },
      { outStart: 0.5, srcStart: 0.5, srcEnd: 1, speed: 3 },
      { outStart: 0.5 + 0.5 / 3, srcStart: 1, srcEnd: 2, speed: 1 },
    ]);
    expect(clipSegments(0, 4.5, [[0, 4.5]])[0].speed).toBe(5);
    expect(clipSegments(0, 20, [[0, 20]])[0].speed).toBe(8);
  });

  it('clips gaps to the edit and ignores ones outside it', () => {
    const segments = clipSegments(2, 5, [[0, 1], [4, 9]]);
    expect(segments.map((s) => [s.srcStart, s.srcEnd, s.speed])).toEqual([
      [2, 4, 1],
      [4, 5, 3],
    ]);
  });

  it('maps output time to clip time and back', () => {
    const segments = clipSegments(1, 4, [[2, 3]]);
    expect(playedSeconds(segments)).toBeCloseTo(2 + 1 / 3, 6);
    expect(sourceSeconds(segments, 0, 1)).toBe(1);
    expect(sourceSeconds(segments, 1 + 1 / 6, 1)).toBeCloseTo(2.5, 6);
    expect(sourceSeconds(segments, 99, 1)).toBe(4);
    expect(outputSeconds(segments, 2.5)).toBeCloseTo(1 + 1 / 6, 6);
    expect(outputSeconds(segments, 9)).toBeNull();
  });
});

describe('recap timing', () => {
  it('is 2.6 s plus 0.4 s per bullet, capped at 5.8 s', () => {
    const three = summary(build(script({ summary: ['a', 'b', 'c'] }), manifest()).blocks);
    expect(three.durationSeconds).toBeCloseTo(TIMING.crossfadeSeconds + 2.6 + 3 * 0.4, 1);
    const many = summary(build(script({ summary: Array.from({ length: 12 }, (_, i) => `b${i}`) }), manifest()).blocks);
    expect(many.durationSeconds).toBeCloseTo(TIMING.crossfadeSeconds + TIMING.summary.ceiling, 1);
  });

  it('lets a long outro line play out', () => {
    const block = summary(build(script(), manifest(), { outro: { file: 'vo/outro.mp3', durationSeconds: 8 } }).blocks);
    expect(block.durationSeconds).toBeCloseTo(TIMING.crossfadeSeconds + 8 + TIMING.summary.voiceoverPad, 1);
  });
});

describe('determinism', () => {
  it('produces identical output for identical input', () => {
    const a = build(script(), manifest(), { a: { file: 'vo/a.mp3', durationSeconds: 5 } });
    const b = build(script(), manifest(), { a: { file: 'vo/a.mp3', durationSeconds: 5 } });
    expect(JSON.stringify(a)).toBe(JSON.stringify(b));
  });
});

describe('shot kinds', () => {
  it('carries kind and title from the manifest onto the shot block', () => {
    const m = manifest();
    m.shots[0] = { ...m.shots[0], kind: 'terminal', title: 'Tests' };
    const block = firstShot(build(script(), m).blocks);
    expect(block.manifestShot.kind).toBe('terminal');
    expect(block.manifestShot.title).toBe('Tests');
  });

  it('frames every kind but page with the window bar', () => {
    expect(framing(undefined)).toBe('browser');
    expect(framing('page')).toBe('browser');
    for (const kind of ['request', 'terminal', 'code', 'visual'] as const) {
      expect(framing(kind)).toBe('window');
    }
    expect(isDarkWindow('terminal')).toBe(true);
    expect(isDarkWindow('code')).toBe(false);
    expect(isDarkWindow('request')).toBe(false);
  });
});
