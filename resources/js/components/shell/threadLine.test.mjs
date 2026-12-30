import assert from 'node:assert/strict';
import test from 'node:test';
import { snoozeDay } from '../../lib/snoozeDays.ts';
import { pullRequestsAtTheEnd, threadLine } from './threadLine.ts';

const pullRequest = (fields = {}) => ({ number: 854, url: '#', state: 'open', ciStatus: 'passing', repo: 'acme/app', review: null, ...fields });
const row = (fields) => ({ status: 'stopped', viewerState: 'your_turn', stateLine: null, needsYouReason: null, needsYouLabel: null, needsYouDetail: null, step: null, isFailed: false, isPausedForUpdate: false, lastActivityAt: null, children: [], pullRequests: [], ...fields });
const children = (...states) => states.map((state) => ({ state }));
const minutesAgo = (minutes) => new Date(Date.now() - minutes * 60_000).toISOString();

/** The line as a person reads it. */
function read(fields, withNumber = true) {
    const line = threadLine(row(fields), withNumber);

    return line === null ? null : line.number === null ? line.text : `#${line.number}, ${line.text}`;
}

const aboutThePullRequest = {
    'CI passed · your review': '#854, ready for your review',
    'Review requested': '#854, waits for your review',
    'To review': '#854, ready for review',
    'You approved': '#854, ready to merge',
    'You approved · 2 optional failed': '#854, ready to merge, 2 optional failed',
    'Changes requested': '#854, changes requested',
    Conflicts: '#854, merge conflicts',
    'CI failed': '#854, CI failed',
    'Yak found problems': '#854, Yak found problems',
    'Branch behind': '#854, behind its base branch',
    'Draft · CI passed': '#854, a draft, CI passed',
    'Checking with GitHub': '#854, checking with GitHub',
    'CI is running': '#854, CI is running',
    'CI is running · Yak is checking': '#854, CI is running',
    'Yak is checking': '#854, Yak is checking',
    'Needs another approval': '#854, needs another approval',
    'Review by sam-lee': '#854, waits for sam-lee',
    'Review by sam-lee and 2 more': '#854, waits for sam-lee and 2 more',
    'Fixing merge conflicts': '#854, fixing merge conflicts',
    'Fixing feedback': '#854, fixing feedback',
};

for (const [stateLine, words] of Object.entries(aboutThePullRequest)) {
    test(`"${stateLine}" reads "${words}"`, () => assert.equal(read({ stateLine, pullRequests: [pullRequest(), pullRequest({ number: 7, state: 'merged' })] }), words));
}

test('without one pull request to name, the line starts with a capital', () => {
    const stateLine = 'CI is running';

    assert.equal(read({ stateLine }), 'CI is running');
    assert.equal(read({ stateLine, pullRequests: [pullRequest(), pullRequest({ number: 855 })] }), 'CI is running');
    assert.equal(read({ stateLine, pullRequests: [pullRequest()] }, false), 'CI is running');
});

test('a second review checks the fixes', () => {
    assert.equal(read({ stateLine: 'Yak is checking', pullRequests: [pullRequest({ review: { tone: 'warn', mustFix: 0, activity: 'running' } })] }), '#854, Yak checks the fixes');
});

test('a line that no pull request explains stays as the server wrote it', () => {
    for (const stateLine of ['On sierra', 'Waiting on Sam Lee', 'Asks Priya', 'Still to do: the settings page', 'Back from snooze', 'Stopped', 'Not on GitHub yet', 'Which repository?']) {
        assert.equal(read({ stateLine, pullRequests: [pullRequest()] }), stateLine);
    }
    assert.equal(read({ stateLine: 'Queued' }), 'Waits for a free place');
    assert.equal(read({ stateLine: 'Recording walkthrough' }), 'Recording the walkthrough');
    assert.equal(read({ stateLine: 'Step held · Push to main' }), 'Step held: Push to main');
});

test('a question stands there in its own words', () => {
    const question = (stateLine, needsYouDetail) => read({ viewerState: 'needs_you', needsYouReason: 'question', stateLine, needsYouLabel: 'Asked you a question', needsYouDetail });

    assert.equal(question('Asked you a question', 'Close them, or only hide them?'), 'Close them, or only hide them?');
    assert.equal(question('Asks a question', 'Close them, or only hide them?'), 'Close them, or only hide them?');
    assert.equal(question('Asked you a question', null), 'Asked you a question');
    assert.equal(question('Website asks you', 'Which form?'), 'Website asks you: Which form?');
    assert.equal(question('2 sub-threads need you', null), '2 sub-threads need you');
});

test('a row that stopped says why', () => {
    const stopped = (stateLine, needsYouDetail) => ({ viewerState: 'needs_you', needsYouReason: 'blocked', stateLine, needsYouLabel: stateLine, needsYouDetail });

    assert.equal(read(stopped('Blocked', 'Usage limit reached')), 'Usage limit reached');
    assert.equal(read(stopped('Failed', 'The disk is full')), 'Failed: The disk is full');
    assert.equal(read(stopped('Failed', '')), 'Failed');
    assert.equal(read(stopped('Website: Failed', 'The disk is full')), 'Website: Failed');
    // The failure of a teammate asks nothing of the viewer.
    assert.equal(read({ isFailed: true }), 'Failed');
});

test('only what asks the person has a colour, and a failure has its own', () => {
    const tone = (fields) => threadLine(row(fields)).tone;

    assert.equal(tone({ viewerState: 'needs_you', stateLine: 'Pick a page' }), 'accent');
    assert.equal(tone({ viewerState: 'review_for_you', stateLine: 'Review requested' }), 'accent');
    assert.equal(tone({ viewerState: 'needs_you', stateLine: 'Failed', isFailed: true }), 'fail');
    assert.equal(tone({ isFailed: true }), 'fail');
    assert.equal(tone({ viewerState: 'ready_to_merge', stateLine: 'You approved' }), null);
    assert.equal(tone({ viewerState: 'working', status: 'running' }), null);
    assert.equal(tone({ viewerState: 'needs_you', stateLine: 'Pick a page', isDusty: true }), null);
});

test('a thread that works names its step, short enough for the row', () => {
    const at = (step) => read({ viewerState: 'working', status: 'running', step });

    assert.equal(at('Run the tests'), 'Run the tests');
    assert.equal(at('Fix the glitches: the list moves as one, the outline and the line above'), 'Fix the glitches');
    assert.equal(at('Quiet the header (four controls), and show the rest when it helps'), 'Quiet the header');
    // Nothing stands before the first comma that says enough, so the row cuts the whole step.
    assert.equal(at('Read, compare and describe the three ways to run a sandbox'), 'Read, compare and describe the three ways to run a sandbox');
});

test('a thread that works without a list of steps says what its family does', () => {
    const working = { viewerState: 'working' };

    assert.equal(read({ ...working, status: 'running' }), 'Working');
    assert.equal(read({ ...working, children: children('working', 'done') }), '1 sub-thread working');
    assert.equal(read({ ...working, status: 'running', step: 'Run the tests', children: children('working') }), 'Run the tests');
    assert.equal(read({ ...working, status: 'running', isPausedForUpdate: true, step: 'Run the tests' }), 'Paused for update');
    assert.equal(read({ ...working, status: 'waiting_for_repository' }), 'Waiting for repository setup');
});

test('the state that a main thread takes from its sub-threads counts them', () => {
    const family = (stateLine) => read({ viewerState: 'working', stateLine });

    assert.equal(family('1 of 3 sub-threads · needs you'), '1 sub-thread needs you');
    assert.equal(family('2 of 3 sub-threads · needs you'), '2 sub-threads need you');
    assert.equal(family('1 of 3 sub-threads · review for you'), '1 sub-thread to review');
    assert.equal(family('1 of 3 sub-threads · your turn'), '1 sub-thread waits for you');
    assert.equal(family('2 of 3 sub-threads · your turn'), '2 sub-threads wait for you');
    assert.equal(family('2 of 3 sub-threads · working'), '2 sub-threads working');
    assert.equal(family('2 of 3 sub-threads · CI is running'), 'CI runs on 2 sub-threads');
    assert.equal(family('1 of 3 sub-threads · waiting on others'), '1 sub-thread waiting');
});

test('a thread that ended says when', () => {
    assert.equal(read({ lastActivityAt: minutesAgo(52) }), 'Finished 52 minutes ago');
    assert.equal(read({ stateLine: 'Finished', lastActivityAt: minutesAgo(180) }), 'Finished 3 hours ago');
    assert.equal(read({ children: children('done', 'done'), lastActivityAt: minutesAgo(52) }), '2 sub-threads done, 52 minutes ago');
    assert.equal(read({ children: children('waiting', 'done'), lastActivityAt: minutesAgo(52) }), '1 sub-thread waiting');
    assert.equal(read({ lastActivityAt: null }), 'Finished');
});

test('a thread whose only pull request was closed says so', () => {
    assert.equal(read({ pullRequests: [pullRequest({ state: 'closed' })], lastActivityAt: minutesAgo(52) }), '#854, closed without merging');
    // A reply that came after the merge is what is new.
    assert.equal(read({ pullRequests: [pullRequest({ state: 'merged' })], lastActivityAt: minutesAgo(52) }), 'Finished 52 minutes ago');
});

test('a thread of somebody else without a line names what it waits for', () => {
    assert.equal(read({ viewerState: 'waiting_on_others' }), 'Without an owner');
    assert.equal(read({ viewerState: 'waiting_on_others', children: children('waiting') }), '1 sub-thread waiting');
});

test('a snoozed thread says only when it comes back', () => {
    const snoozedUntil = new Date(Date.now() + 3 * 86_400_000).toISOString();
    const until = `Until ${snoozeDay(new Date(snoozedUntil))}`;

    assert.equal(read({ snoozedUntil, stateLine: 'Review requested', viewerState: 'review_for_you', pullRequests: [pullRequest()] }), until);
    assert.equal(read({ snoozedUntil, viewerState: 'merged' }), until);
    assert.equal(threadLine(row({ snoozedUntil, viewerState: 'needs_you', stateLine: 'Failed', isFailed: true })).tone, null);
});

test('a merged or closed thread needs no line, only its pull requests at the end of the title', () => {
    const merged = { viewerState: 'merged', stateLine: 'Merged' };

    assert.equal(read(merged), null);
    assert.equal(read({ viewerState: 'closed' }), null);
    // A person can claim it, and reads why it is there.
    assert.equal(threadLine(row(merged), true, true).text, 'Merged');
    assert.equal(pullRequestsAtTheEnd([]), null);
    assert.equal(pullRequestsAtTheEnd([pullRequest({ state: 'merged' })]), '#854');
    assert.equal(pullRequestsAtTheEnd([pullRequest({ state: 'merged' }), pullRequest({ state: 'merged' }), pullRequest({ state: 'closed' })]), '2 changes');
    assert.equal(pullRequestsAtTheEnd([pullRequest({ state: 'closed' }), pullRequest({ state: 'closed' })]), '2 closed');
    assert.equal(pullRequestsAtTheEnd([pullRequest(), pullRequest({ state: 'draft' }), pullRequest({ state: 'merged' })]), '2 open');
});

test('an idea counts its builds in the words of a build', () => {
    assert.equal(threadLine(row({ viewerState: 'your_turn', stateLine: '1 of 2 builds · your turn' })).text, '1 build waits for you');
    assert.equal(threadLine(row({ viewerState: 'ready_to_merge', stateLine: '2 of 3 builds · ready to merge' })).text, '2 builds ready to merge');
    assert.equal(threadLine(row({ viewerState: 'checks_running', stateLine: '1 of 1 builds · CI is running' })).text, 'CI runs on 1 build');
});
