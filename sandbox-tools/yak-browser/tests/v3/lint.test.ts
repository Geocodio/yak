import { test } from 'node:test';
import assert from 'node:assert';
import { mkdirSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { lintScriptStatic, lintScriptWarnings } from '../../src/v3/lint.ts';

/** A minimal script that passes every static rule. */
export function validScript(): any {
  return {
    version: 3,
    title: 'ZIP-level demographics and national benchmarks in the Census guide',
    summary: ['Eleven geography levels documented', 'ZIP vs ZCTA explained', 'Worked benchmark example'],
    outro: 'Not shown: the update email, which goes out on release.',
    shots: [
      {
        id: 'levels',
        chapter: 'Geography levels',
        say: 'The guide now lists all eleven geography levels.',
        do: [{ navigate: '/guides/demographics-census/' }, { scroll_to: 'ul.levels' }],
        focus: 'ul.levels',
      },
      {
        id: 'zcta',
        chapter: 'Geography levels',
        say: 'ZIP codes resolve to ZCTAs, with a warning for addresses without one.',
        do: [{ scroll_to: 'section#zcta' }],
        focus: 'section#zcta',
      },
      {
        id: 'benchmark',
        chapter: 'Benchmarks',
        say: 'The worked example compares a county with the national average.',
        do: [{ click: 'a#benchmark' }],
        focus: 'table.benchmark',
      },
    ],
    screenshots: [{ id: 'zcta-section', caption: 'The new ZCTA section with its warning', after_shot: 'zcta' }],
  };
}

test('a valid script produces no errors', () => {
  assert.deepStrictEqual(lintScriptStatic(validScript()), []);
});

test('rejects a non-object', () => {
  assert.ok(lintScriptStatic('nope').some((e) => /must be a JSON object/.test(e)));
});

test('rejects the wrong version', () => {
  const s = validScript();
  s.version = 2;
  assert.ok(lintScriptStatic(s).some((e) => /version must be 3/.test(e)));
});

test('rejects a title over 90 characters', () => {
  const s = validScript();
  s.title = 'x'.repeat(91);
  assert.ok(lintScriptStatic(s).some((e) => /title/.test(e) && /90/.test(e)));
});

test('accepts a script with no outro, and an old script that still has an intro', () => {
  const s = validScript();
  delete s.outro;
  s.intro = 'An intro from an older script.';
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects an outro that is not a Not shown line, or is over 120 characters', () => {
  const s = validScript();
  s.outro = 'Ready for review.';
  assert.ok(lintScriptStatic(s).some((e) => /Not shown/.test(e)));
  s.outro = `Not shown: ${'x'.repeat(111)}`;
  assert.ok(lintScriptStatic(s).some((e) => /outro/.test(e) && /120/.test(e)));
});

test('rejects an empty summary', () => {
  const s = validScript();
  s.summary = [];
  assert.ok(lintScriptStatic(s).some((e) => /summary must have 1-5/.test(e)));
});

test('rejects a summary bullet over 60 characters', () => {
  const s = validScript();
  s.summary = ['x'.repeat(61), 'fine'];
  assert.ok(lintScriptStatic(s).some((e) => /summary\[0\]/.test(e) && /60/.test(e)));
});

test('accepts one shot and one chapter', () => {
  const s = validScript();
  s.shots = s.shots.slice(0, 1);
  s.summary = ['One'];
  s.screenshots = [{ id: 'levels-shot', caption: 'The levels', after_shot: 'levels' }];
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects 13 shots', () => {
  const s = validScript();
  s.shots = Array.from({ length: 13 }, (_, i) => ({ id: `s${i}`, chapter: 'A', say: 'The page shows it.', do: [{ scroll_to: `#s${i}` }] }));
  assert.ok(lintScriptStatic(s).some((e) => e.includes('shots must have 1-12 entries')));
});

test('rejects duplicate shot ids', () => {
  const s = validScript();
  s.shots[1].id = s.shots[0].id;
  assert.ok(lintScriptStatic(s).some((e) => /duplicate shot id/.test(e)));
});

test('rejects a shot id that is not a slug', () => {
  const s = validScript();
  s.shots[0].id = 'Not A Slug';
  assert.ok(lintScriptStatic(s).some((e) => /slug/.test(e)));
});

test('rejects a say over 90 characters', () => {
  const s = validScript();
  s.shots[0].say = 'word ' + 'x'.repeat(90);
  assert.ok(lintScriptStatic(s).some((e) => /say/.test(e) && /90/.test(e)));
});

test('rejects a say over 14 words', () => {
  const s = validScript();
  s.shots[0].say = new Array(15).fill('word').join(' ');
  assert.ok(lintScriptStatic(s).some((e) => /14 words/.test(e)));
});

test('rejects an empty do list', () => {
  const s = validScript();
  s.shots[0].do = [];
  assert.ok(lintScriptStatic(s).some((e) => /1-6 actions/.test(e)));
});

test('rejects more than six actions', () => {
  const s = validScript();
  s.shots[0].do = new Array(7).fill({ scroll_to: 'body' });
  assert.ok(lintScriptStatic(s).some((e) => /1-6 actions/.test(e)));
});

test('rejects a shot made only of waits', () => {
  const s = validScript();
  s.shots[0].do = [{ wait: 500 }];
  assert.ok(lintScriptStatic(s).some((e) => /at least one physical action/.test(e)));
});

test('rejects an unknown action key', () => {
  const s = validScript();
  s.shots[0].do = [{ teleport: '/x' }];
  assert.ok(lintScriptStatic(s).some((e) => /unknown action/.test(e)));
});

test('rejects a fill without a value', () => {
  const s = validScript();
  s.shots[0].do = [{ fill: 'input#q' }];
  assert.ok(lintScriptStatic(s).some((e) => /fill.*value/.test(e)));
});

test('rejects a numeric wait over 5000 ms', () => {
  const s = validScript();
  s.shots[0].do = [{ navigate: '/' }, { wait: 5001 }];
  assert.ok(lintScriptStatic(s).some((e) => /wait.*5000/.test(e)));
});

test('accepts a single chapter', () => {
  const s = validScript();
  for (const shot of s.shots) shot.chapter = 'Only one';
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects more than five chapters', () => {
  const s = validScript();
  s.shots = ['a', 'b', 'c', 'd', 'e', 'f'].map((c, i) => ({
    id: `s${i}`,
    chapter: `Chapter ${c}`,
    say: 'The page shows the change.',
    do: [{ scroll_to: 'body' }],
  }));
  assert.ok(lintScriptStatic(s).some((e) => /1-5 distinct chapters/.test(e)));
});

test('rejects non-contiguous chapters', () => {
  const s = validScript();
  s.shots[0].chapter = 'A';
  s.shots[1].chapter = 'B';
  s.shots[2].chapter = 'A';
  assert.ok(lintScriptStatic(s).some((e) => /contiguous/.test(e)));
});

test('rejects the reserved chapter names', () => {
  for (const reserved of ['Intro', 'Result', 'Before']) {
    const s = validScript();
    s.shots[0].chapter = reserved;
    assert.ok(
      lintScriptStatic(s).some((e) => /reserved chapter name/.test(e)),
      `${reserved} should be reserved`,
    );
  }
});

test('rejects two consecutive shots with the same focus and identical do', () => {
  const s = validScript();
  s.shots[1].do = JSON.parse(JSON.stringify(s.shots[0].do));
  s.shots[1].focus = s.shots[0].focus;
  assert.ok(lintScriptStatic(s).some((e) => /repeats the previous shot/.test(e)));
});

test('rejects localhost and preview hostnames in text fields', () => {
  const s = validScript();
  s.outro = 'Not shown: http://localhost:8000 itself.';
  assert.ok(lintScriptStatic(s).some((e) => /must not mention hostnames/.test(e)));

  const t = validScript();
  t.shots[0].say = 'The page at 127.0.0.1 now lists every level.';
  assert.ok(lintScriptStatic(t).some((e) => /must not mention hostnames/.test(e)));
});

test('rejects the word Yak in text fields', () => {
  const s = validScript();
  s.outro = 'Not shown: what Yak did.';
  assert.ok(lintScriptStatic(s).some((e) => /must not mention "Yak"/.test(e)));
});

// The renderer stretches a short cut to 10 s, so no script is too short.
test('the shortest possible script passes', () => {
  const s = validScript();
  s.shots = [{ id: 'a', chapter: 'A', say: 'Short.', do: [{ scroll_to: 'body' }] }];
  delete s.outro;
  s.summary = ['One'];
  s.screenshots = [{ id: 'a-shot', caption: 'It', after_shot: 'a' }];
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects a script whose estimated cut is over 90 seconds', () => {
  const s = validScript();
  s.shots = Array.from({ length: 12 }, (_, i) => ({
    id: `s${i}`,
    chapter: i < 6 ? 'A' : 'B',
    say: 'The page shows it.',
    do: [{ scroll_to: `#s${i}` }, { click: 'a' }, { click: 'b' }, { click: 'c' }, { click: 'd' }, { type: 'x'.repeat(40) }],
    focus: `#s${i}`,
  }));
  assert.ok(lintScriptStatic(s).some((e) => /estimated cut length .* at most 90 s/.test(e)));
});

test('warns, without failing, when the cut runs past 45 seconds', () => {
  const s = validScript();
  s.shots = Array.from({ length: 8 }, (_, i) => ({
    id: `s${i}`,
    chapter: 'A',
    say: 'The page shows it.',
    do: [{ scroll_to: `#s${i}` }, { click: 'a' }, { click: 'b' }],
    focus: `#s${i}`,
  }));
  assert.ok(!lintScriptStatic(s).some((e) => /estimated cut length/.test(e)));
  assert.ok(lintScriptWarnings(s).some((w) => /aim for 15-45 s/.test(w)));
  assert.deepStrictEqual(lintScriptWarnings(validScript()), []);
});

test('requires between one and five screenshots', () => {
  const s = validScript();
  s.screenshots = [];
  assert.ok(lintScriptStatic(s).some((e) => /screenshots must have 1-5/.test(e)));

  const t = validScript();
  t.screenshots = new Array(6).fill(0).map((_, i) => ({ id: `s${i}`, caption: 'A caption', after_shot: 'zcta' }));
  assert.ok(lintScriptStatic(t).some((e) => /screenshots must have 1-5/.test(e)));
});

test('rejects duplicate screenshot ids', () => {
  const s = validScript();
  s.screenshots = [
    { id: 'dup', caption: 'One', after_shot: 'zcta' },
    { id: 'dup', caption: 'Two', after_shot: 'levels' },
  ];
  assert.ok(lintScriptStatic(s).some((e) => /duplicate screenshot id/.test(e)));
});

test('rejects an after_shot that names no shot', () => {
  const s = validScript();
  s.screenshots[0].after_shot = 'nope';
  assert.ok(lintScriptStatic(s).some((e) => /after_shot "nope"/.test(e)));
});

test('rejects a caption over 100 characters', () => {
  const s = validScript();
  s.screenshots[0].caption = 'x'.repeat(101);
  assert.ok(lintScriptStatic(s).some((e) => /caption/.test(e) && /100/.test(e)));
});

test('rejects localhost in a caption', () => {
  const s = validScript();
  s.screenshots[0].caption = 'The page on localhost:5173';
  assert.ok(lintScriptStatic(s).some((e) => /must not mention hostnames/.test(e)));
});

test('requires a screenshot without after_shot to carry its own do list', () => {
  const s = validScript();
  s.screenshots[0] = { id: 'standalone', caption: 'A standalone capture' };
  assert.ok(lintScriptStatic(s).some((e) => /after_shot or its own do/.test(e)));
});

test('accepts a screenshot with its own do list', () => {
  const s = validScript();
  s.screenshots[0] = {
    id: 'standalone',
    caption: 'A standalone capture',
    do: [{ navigate: '/other' }, { scroll_to: 'main' }],
  };
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects a shot with a missing chapter', () => {
  const s = validScript();
  s.shots[0].chapter = '';
  assert.ok(lintScriptStatic(s).some((e) => /chapter is required/.test(e)));
});

test('rejects a shot whose focus is present but empty', () => {
  const s = validScript();
  s.shots[0].focus = '';
  assert.ok(lintScriptStatic(s).some((e) => /focus must be a non-empty selector/.test(e)));
});

test('rejects a shots entry that is not an object', () => {
  const s = validScript();
  s.shots[0] = 'nope';
  assert.ok(lintScriptStatic(s).some((e) => /shot must be an object/.test(e)));
});

test('rejects a do entry that is not an object', () => {
  const s = validScript();
  s.shots[0].do = [42];
  assert.ok(lintScriptStatic(s).some((e) => /action must be an object/.test(e)));
});

// Finding 1: a malformed intro/outro/summary must not reach
// estimatedCutSeconds() and throw — it must be reported as a lint error like
// everything else. Regression coverage for src/v3/lint.ts:206-213.

test('a malformed outro produces lint errors instead of throwing', () => {
  const s = validScript();
  s.outro = 42;
  let errors: string[] = [];
  assert.doesNotThrow(() => {
    errors = lintScriptStatic(s);
  });
  assert.ok(errors.some((e) => /outro is only for a "Not shown/.test(e)));
});

test('a missing summary produces lint errors instead of throwing', () => {
  const s = validScript();
  delete s.summary;
  let errors: string[] = [];
  assert.doesNotThrow(() => {
    errors = lintScriptStatic(s);
  });
  assert.ok(errors.some((e) => /summary must have 1-5 bullets/.test(e)));
});

test('a non-array summary produces lint errors instead of throwing', () => {
  const s = validScript();
  s.summary = 'not an array';
  let errors: string[] = [];
  assert.doesNotThrow(() => {
    errors = lintScriptStatic(s);
  });
  assert.ok(errors.some((e) => /summary must have 1-5 bullets/.test(e)));
});

// New shot kinds

function withShots(shots: any[]): any {
  const s = validScript();
  s.shots = shots.map((shot, i) => ({ id: `n${i}`, chapter: 'Proof', say: 'The result is shown here.', ...shot }));
  s.screenshots = [{ id: 'n0-shot', caption: 'It', after_shot: 'n0' }];
  return s;
}

test('accepts each new action', () => {
  const s = withShots([
    { do: [{ request: 'Free tier used up', compare: true }] },
    { do: [{ run: 'tool --version', highlight: ['1.2'] }] },
    { do: [{ code: 'app/X.php', lines: '10-20', diff: true }] },
    { do: [{ show: 'visuals/t.html' }] },
    { do: [{ step: 2 }] },
  ]);
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('rejects a hostname in run', () => {
  const s = withShots([{ do: [{ run: 'curl http://localhost:8000/x' }] }]);
  assert.ok(lintScriptStatic(s).includes('shots[0].do[0]: run contains a hostname'));
});

test('rejects code lines over 18', () => {
  const s = withShots([{ do: [{ code: 'app/X.php', lines: '1-19' }] }]);
  assert.ok(lintScriptStatic(s).some((e) => e.includes('code shows at most 18 lines')));
});

test('rejects malformed code lines', () => {
  const s = withShots([{ do: [{ code: 'app/X.php', lines: '20-10' }] }]);
  assert.ok(lintScriptStatic(s).some((e) => e.includes('lines must look like')));
});

test('rejects a visual with no proof next to it', () => {
  const s = withShots([{ do: [{ show: 'visuals/t.html' }] }]);
  assert.ok(lintScriptStatic(s).includes('shots[0]: a visual must sit next to a page, request, terminal or code shot of the same chapter'));
});

test('a visual next to a proof of another chapter is rejected', () => {
  const s = withShots([{ do: [{ request: 'A' }] }, { chapter: 'Other', do: [{ show: 'v.html' }] }]);
  assert.ok(lintScriptStatic(s).some((e) => e.includes('shots[1]: a visual must sit next to')));
});

test('rejects code identifiers in spoken text', () => {
  for (const spoken of ['The free_tier_low flag is set.', 'It sends X-Credits-Remaining back.']) {
    const token = spoken.includes('_') ? 'free_tier_low' : 'X-Credits-Remaining';
    const say = withShots([{ say: spoken, do: [{ scroll_to: 'body' }] }]);
    assert.ok(lintScriptStatic(say).includes(`shots[0].say: say it in plain words; the narration reads this aloud: ${token}`));
    const outro = validScript();
    outro.outro = `Not shown: ${spoken}`;
    assert.ok(lintScriptStatic(outro).includes(`outro: say it in plain words; the narration reads this aloud: ${token}`));
  }
});

test('warns when most shots are code', () => {
  const codeShot = (i: number) => ({ do: [{ code: `app/F${i}.php`, lines: '1-5' }] });
  const warned = lintScriptWarnings(withShots([codeShot(0), codeShot(1), { do: [{ scroll_to: 'body' }] }]));
  assert.deepStrictEqual(warned, ['most shots are code; prove the change with requests, pages or the terminal and keep code for points nothing running can show']);
  assert.deepStrictEqual(lintScriptWarnings(withShots([codeShot(0), { do: [{ scroll_to: 'body' }] }, { do: [{ run: 'ls' }] }])), []);
  assert.deepStrictEqual(lintScriptWarnings('nope'), []);
});

test('rejects step without a visual before it', () => {
  const s = withShots([{ do: [{ scroll_to: 'body' }] }, { do: [{ step: 2 }] }]);
  assert.ok(lintScriptStatic(s).some((e) => e.includes('step needs a show in this shot or in an earlier shot that only steps through it')));
});

test('step is fine after a show in the same shot', () => {
  const s = withShots([{ do: [{ scroll_to: 'body' }] }, { do: [{ show: 'v.html' }, { step: 2 }] }]);
  assert.deepStrictEqual(lintScriptStatic(s), []);
});

test('context: unknown request, compare and diff checks', () => {
  const ctx = {
    requestNames: new Set(['Known']),
    comparable: new Set<string>(),
    diffFiles: new Map<string, [number, number][]>([['app/Y.php', [[1, 5]]]]),
  };
  const lint = (action: any) => lintScriptStatic(withShots([{ do: [action] }]), ctx);
  assert.ok(lint({ request: 'X' }).includes('shots[0].do[0]: request "X" is not in requests.json'));
  assert.ok(lint({ request: 'Known', compare: true }).includes('shots[0].do[0]: request "Known" has no response from other code to compare'));
  assert.ok(lint({ code: 'app/X.php', lines: '1-5' }).includes('shots[0].do[0]: code: app/X.php is not in the diff'));
  assert.ok(lint({ code: 'app/Y.php', lines: '10-20' }).includes('shots[0].do[0]: code: app/Y.php 10-20 is not in the diff'));
  assert.deepStrictEqual(lint({ code: 'app/Y.php', lines: '3-9' }), []);
});

test('context: show file must exist and be self-contained', () => {
  const dir = mkdtempSync(join(tmpdir(), 'lint-'));
  mkdirSync(join(dir, 'visuals'));
  writeFileSync(join(dir, 'visuals/ok.html'), '<svg></svg>');
  writeFileSync(join(dir, 'visuals/bad.html'), '<script>1</script>');
  writeFileSync(join(dir, 'visuals/ext.html'), '<img src="https://x.test/a.png">');
  const lint = (file: string) => lintScriptStatic(withShots([{ do: [{ request: 'A' }] }, { do: [{ show: file }] }]), { artifactsDir: dir });
  assert.ok(lint('visuals/t.html').includes('shots[1].do[0]: show: visuals/t.html does not exist'));
  assert.ok(lint('visuals/bad.html').includes('shots[1].do[0]: show: visuals/bad.html must be self-contained (no script, iframe, foreignObject or @import)'));
  assert.ok(lint('visuals/ext.html').some((e) => e.includes('must be self-contained')));
  assert.deepStrictEqual(lint('visuals/ok.html'), []);
  assert.ok(lint('../secret.html').includes('shots[1].do[0]: show: ../secret.html must be an .html or .svg file under visuals/'));
  assert.ok(lint('visuals/../notes.html').some((e) => e.includes('under visuals/')));
  assert.ok(lint('visuals/notes.txt').includes('shots[1].do[0]: show: visuals/notes.txt must be an .html or .svg file under visuals/'));
});

test('code needs lines', () => {
  const s = withShots([{ do: [{ code: 'app/X.php' }] }]);
  assert.ok(lintScriptStatic(s).includes('shots[0].do[0]: code needs lines, at most 18'));
});

test('a step carries through step-only shots after a show, and not past a page shot', () => {
  const ok = withShots([{ do: [{ run: 'ls' }] }, { do: [{ show: 'visuals/t.html' }] }, { do: [{ step: 2 }] }, { do: [{ step: 3 }] }]);
  assert.deepStrictEqual(lintScriptStatic(ok), []);
  const broken = withShots([{ do: [{ show: 'visuals/t.html' }] }, { do: [{ scroll_to: 'body' }] }, { do: [{ step: 2 }] }]);
  assert.ok(lintScriptStatic(broken).some((e) => e.includes('shots[2].do[0]: step needs a show')));
});

test('the example actions the recording prompt teaches lint clean', () => {
  const s = withShots([
    { do: [{ navigate: '/orders/42' }, { scroll_to: '#total' }], focus: '#total' },
    { do: [{ request: 'Order total', compare: true }] },
    { do: [{ run: 'acme export --format csv orders.csv', highlight: ['orders.csv'] }] },
    { do: [{ code: 'app/Orders/Totals.php', lines: '12-24', diff: true }] },
    { do: [{ show: 'visuals/order-flow.svg' }] },
    { do: [{ step: 2 }] },
    { do: [{ step: 3 }] },
  ]);
  assert.deepStrictEqual(lintScriptStatic(s), []);
  const known = new Set(['Order total']);
  assert.deepStrictEqual(lintScriptStatic(s, { requestNames: known, comparable: known }).filter((e) => e.includes('request')), []);
});
