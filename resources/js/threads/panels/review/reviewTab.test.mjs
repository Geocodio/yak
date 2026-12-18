import assert from 'node:assert/strict';
import { test } from 'node:test';
import { barOf, countsOf, excerptFromPatch, focusOf, headlineOf, itemMessage, meterOf, phaseOf, queueOf, readyChecks, statusLineOf, statusOf, tabBadgeOf, timelineOf, yakGroupText } from './reviewTab.ts';

const item = (key, state, extra = {}) => ({ key, findingId: 1, stepId: null, severity: 'should_fix', category: null, isQuestion: false, source: 'yak', authorLogin: null, file: 'a.php', line: 3, sentence: 'x', foundIn: { kind: 'round', round: 1 }, state, reason: null, sha: null, commitUrl: null, confirmedInRound: null, answer: null, reply: null, proof: null, rating: null, ...extra });
const round = (key, number, at, extra = {}) => ({ key, kind: 'round', number, at, sha: 'abc1234', scope: 'full', state: 'done', verdict: 'Changes needed', summary: '', counts: { found: 6, mustFix: 1, shouldFix: 3, nits: 1, questions: 1, confirmed: 0, proved: 0, withdrawn: 0 }, githubUrl: null, ...extra });
const review = (extra = {}) => ({ pullRequest: { number: 134, repo: 'acme/app', url: 'u', headSha: null, title: null }, isPrimary: true, state: 'reviewed', skip: null, round: 1, scope: 'full', reviewedSha: 'abc', isBehindHead: false, verdict: 'Changes needed', counts: { mustFix: 0, shouldFix: 0, questions: 0, nits: 0 }, findings: { open: 0, addressed: 0, total: 0, notPosted: 0 }, deep: null, failure: null, tier: { level: 'careful', reasons: [] }, teammates: [], startedAt: null, settingsUrl: null, runLogUrl: '', canRequestReview: true, glyph: null, ...extra });
const view = (items, extra = {}) => ({ review: review(extra.review), tab: { url: 'u', number: 134, repo: 'acme/app', items, rounds: extra.rounds ?? [round('r1', 1, '2026-12-18T09:13:00Z')], commits: extra.commits ?? [], checks: extra.checks ?? { state: 'passed', passed: 14, total: 14 } }, isAddressing: extra.isAddressing ?? false, addressable: extra.addressable ?? 0 });

const common = [item('F3', 'decide'), item('F4', 'decide'), item('F1', 'fixing'), item('F2', 'fixed'), item('F7', 'queued'), item('F10', 'fixing'), item('F8', 'fixing'), item('F5', 'left'), item('F6', 'withdrawn')];

test('the common case leads with the decisions and folds what Yak handles', () => {
    const shown = view(common, { isAddressing: true });

    assert.equal(phaseOf(shown), 'decide');
    assert.deepEqual(headlineOf(shown), { title: '2 decisions need you', sub: 'Yak is handling the other 7 · Changes needed', tone: 'accent' });
    assert.deepEqual(queueOf(common).needsYou.map((entry) => entry.key), ['F3', 'F4']);
    assert.deepEqual(queueOf(common).yak.map((entry) => entry.key), ['F1', 'F2', 'F7', 'F10', 'F8', 'F5', 'F6']);
    assert.deepEqual(yakGroupText('decide', countsOf(common)), { title: 'Yak is handling 7', sub: '5 being fixed · 2 settled' });

    const bar = barOf(shown);
    assert.equal(`${bar.lead} ${bar.rest}`, '2 decisions need you. Yak is handling the other 7.');
    assert.deepEqual(bar.action, { kind: 'answer', label: 'Answer 2 decisions' });
});

test('the bar offers Address before anything started, nothing while Yak works, and Merge when ready', () => {
    const before = view([item('a', 'open'), item('b', 'open')], { addressable: 2 });
    assert.equal(phaseOf(before), 'before');
    assert.deepEqual(barOf(before).action, { kind: 'address', label: 'Address 2 items' });
    assert.equal(barOf(view([item('a', 'open')], { review: { tier: { level: 'quick', reasons: [] } }, addressable: 1 })).action.kind, 'apply');

    const working = view([item('a', 'fixing'), item('b', 'confirmed')], { isAddressing: true });
    assert.equal(phaseOf(working), 'working');
    assert.equal(barOf(working).action, null);
    assert.equal(barOf(working).rest, 'Yak is fixing 1 item; round 2 checks them next.');

    const ready = view([item('a', 'confirmed'), item('b', 'left')], { review: { round: 3, teammates: [{ login: 'priya', state: 'approved', openThreads: 0 }] } });
    assert.equal(phaseOf(ready), 'ready');
    assert.deepEqual(barOf(ready).action, { kind: 'merge', label: 'Merge' });
    assert.equal(barOf(ready).rest, 'All 2 items settled, fixes confirmed, priya approved, checks passed.');
});

test('clean but waiting on a teammate is not ready', () => {
    const waiting = view([item('a', 'confirmed')], { review: { teammates: [{ login: 'priya', state: 'requested', openThreads: 0 }] } });

    assert.equal(phaseOf(waiting), 'waiting');
    assert.equal(barOf(waiting).action, null);
    assert.equal(statusLineOf(waiting).words, "Waiting for priya's review");
    assert.deepEqual(readyChecks(waiting).map((check) => check.isDone), [true, true, false, true]);
});

test('a stopped round keeps Retry locked until the limit resets', () => {
    const stopped = view([item('a', 'fixed')], { review: { state: 'failed', failure: { kind: 'usage_limit', resetsAt: '2026-12-18T14:40:00Z', message: null } } });
    const before = Date.parse('2026-12-18T14:00:00Z');

    assert.equal(phaseOf(stopped), 'stopped');
    assert.equal(barOf(stopped, before).action.disabledUntil, '2026-12-18T14:40:00Z');
    assert.equal(barOf(stopped, Date.parse('2026-12-18T15:00:00Z')).action.disabledUntil, null);
    assert.equal(statusLineOf(stopped).tone, 'warn');
});

test('each item has one mark and a few words', () => {
    assert.deepEqual(statusOf({ state: 'decide' }), { mark: 'decide', words: 'Needs your decision', tone: 'accent' });
    assert.equal(statusOf({ state: 'left' }).words, 'Left as is');
    assert.equal(statusOf({ state: 'open' }, true).words, 'Suggested fix');
    assert.equal(statusOf({ state: 'confirmed' }).mark, 'check');
});

test('the meter is settled, fixing, deciding, then not started', () => {
    assert.deepEqual(meterOf(common).map((segment) => [segment.key, segment.count]), [['settled', 2], ['fixing', 5], ['decide', 2]]);
});

test('the timeline marks finished rounds, the current one and the next', () => {
    const rounds = [round('r1', 1, '2026-12-18T09:13:00Z'), { ...round('deep1', 1, '2026-12-18T09:48:00Z'), kind: 'deep' }, round('r2', 2, '2026-12-18T10:21:00Z')];
    const commits = [{ sha: 'c03be71', url: '', at: '2026-12-18T10:12:00Z', itemKeys: ['F1'] }];
    const parts = timelineOf(view([item('a', 'fixing')], { rounds, commits, isAddressing: true, review: { round: 2 } }));

    assert.deepEqual(parts.map((part) => (part.type === 'node' ? `${part.label}:${part.dot}` : part.style)), ['Round 1:done', 'done', 'Deep review:done', 'done', 'Round 2:done', 'prog', 'Round 3:fut']);
    assert.deepEqual(parts[3].compare, { from: 'deep1', to: 'r2' });
    assert.equal(parts[1].compare, null);

    const ready = timelineOf(view([item('a', 'confirmed')], { rounds, commits }));
    assert.equal(ready.at(-1).dot, 'ok');
    assert.equal(ready.at(-1).isCurrent, true);
});

test('the tab badge counts decisions, or checks when every pull request is ready', () => {
    assert.deepEqual(tabBadgeOf([view(common)]), { kind: 'count', count: 2 });
    assert.deepEqual(tabBadgeOf([view([item('a', 'confirmed')])]), { kind: 'ready' });
    assert.equal(tabBadgeOf([view([item('a', 'fixing')], { isAddressing: true })]), null);
});

test('on a thread with several pull requests the bar speaks about the one that needs the person', () => {
    const ready = { ...view([item('a', 'confirmed')]), tab: { ...view([]).tab, number: 41 } };
    const decide = { ...view(common), tab: { ...view(common).tab, number: 128 } };

    assert.equal(focusOf([ready, decide]).tab.number, 128);
});

test('reads a few lines of the new side of a patch around a line', () => {
    const patch = '@@ -18,4 +18,4 @@\n     public function filename(): string\n     {\n-        return "x";\n+        return \'usage.csv\';\n     }';

    assert.deepEqual(excerptFromPatch(patch, 20, 1), [
        { number: 19, text: '    {', isAdded: false },
        { number: 20, text: "        return 'usage.csv';", isAdded: true },
        { number: 21, text: '    }', isAdded: false },
    ]);
    assert.equal(excerptFromPatch(patch, 90), null);
    assert.equal(excerptFromPatch(null, 20), null);
});

test('words the message that asks Yak to act on one item', () => {
    const left = item('finding:5', 'left', { file: 'app/Exports/UsageCsv.php', line: 33, sentence: '`$rows` holds a query.' });

    assert.equal(itemMessage('fix_anyway', left), 'Fix finding:5 (app/Exports/UsageCsv.php:33) anyway: `$rows` holds a query.');
    assert.equal(itemMessage('dont_fix', left, 'Out of scope.'), "Don't fix finding:5 (app/Exports/UsageCsv.php:33); mark it won't fix and reply on GitHub. Out of scope.");
});
