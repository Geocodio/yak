import assert from 'node:assert/strict';
import { test } from 'node:test';
import { PUBLIC_TEXT_LIMIT, openForNewChecks, boardTitle, checkLabel, checkWords, publicTextProblem, inMergeOrder, isLive, lastMessage, mergeFirstKey, messageTitle, openPullRequestsOf, orderSentence, rowLine, splitFixedStep, stateWord, stepsWords, toneOf, visibleSteps } from './boardWords.ts';

const pullRequest = (extra = {}) => ({ number: 12, url: 'https://github.com/acme/app/pull/12', state: 'open', ciStatus: 'passing', repo: 'acme/app', additions: 30, deletions: 4, changedFiles: 3, ...extra });
const row = (key, extra = {}) => ({ key, threadId: key, position: null, name: key, title: `Build ${key}`, repo: 'acme/app', why: null, state: 'working', stateText: 'Working', steps: [], pullRequest: null, resultSummary: null, messages: [], question: null, takenOver: null, repoIsPublic: false, publicTextChecks: [], publicTextIsSentAndWaits: false, publicTextDecider: null, ...extra });
const board = (rows, extra = {}) => ({ isPlan: true, isWaitingForStart: false, rows, ...extra });

test('rows stand in merge order, and rows without a place keep their order at the end', () => {
    const rows = [row('late'), row('third', { position: 3 }), row('first', { position: 1 }), row('later'), row('second', { position: 2 })];

    assert.deepEqual(inMergeOrder(rows).map(({ key }) => key), ['first', 'second', 'third', 'late', 'later']);
});

test('the title says how far the work is', () => {
    assert.equal(boardTitle(board([row('a', { state: 'planned' }), row('b', { state: 'planned' })], { isWaitingForStart: true })), 'Plan: 2 pull requests');
    assert.equal(boardTitle(board([row('a', { state: 'planned' })], { isWaitingForStart: true })), 'Plan: 1 pull request');
    assert.equal(boardTitle(board([row('a', { state: 'ready' }), row('b', { state: 'ready' }), row('c', { state: 'ready' }), row('d', { state: 'failed' })])), '3 of 4 ready');
    assert.equal(boardTitle(board([row('a', { state: 'ready' }), row('b', { state: 'ready' })])), '2 pull requests ready');
    assert.equal(boardTitle(board([row('a', { state: 'merged' }), row('b', { state: 'ready' })])), '1 of 2 merged');
    assert.equal(boardTitle(board([row('a', { state: 'merged' }), row('b', { state: 'merged' })])), 'All merged');
    assert.equal(boardTitle(board([row('a', { state: 'done' }), row('b')], { isPlan: false })), '1 of 2 done');
    assert.equal(boardTitle(board([row('a', { state: 'done' })], { isPlan: false })), '1 sub-thread done');
});

test('every state has words under the name', () => {
    assert.equal(rowLine(row('a', { state: 'planned' })), 'Build a');
    assert.equal(rowLine(row('a', { stateText: 'Running the tests' })), 'Running the tests');
    assert.equal(rowLine(row('a', { state: 'waiting', stateText: 'Waits for a free place' })), 'Waits for a free place');
    assert.equal(rowLine(row('a', { state: 'needs_you', stateText: 'Asks you', question: { id: 'q', text: 'Which table?' } })), 'Waits for your answer');
    assert.equal(rowLine(row('a', { state: 'needs_you', stateText: 'Pick a page' })), 'Pick a page');
    assert.equal(rowLine(row('a', { state: 'waiting', stateText: 'Waits for a co-owner: Priya' })), 'Waits for a co-owner: Priya');
    assert.equal(rowLine(row('a', { state: 'ready', pullRequest: pullRequest() })), '3 files, checks passed');
    assert.equal(rowLine(row('a', { state: 'ready', pullRequest: pullRequest({ changedFiles: 1, ciStatus: 'none' }) })), '1 file, no checks');
    assert.equal(rowLine(row('a', { state: 'checks', pullRequest: pullRequest({ changedFiles: null, ciStatus: 'pending' }) })), 'Checks are running');
    assert.equal(rowLine(row('a', { state: 'failed', stateText: 'No answer from CI', pullRequest: pullRequest({ ciStatus: 'no_answer' }) }), true), 'No answer from CI');
    assert.equal(rowLine(row('a', { state: 'failed', stateText: 'Failed', messages: [{ id: 1, direction: 'received', kind: 'failure', text: 'The tests need a database.', at: '' }] })), 'The tests need a database.');
    assert.equal(rowLine(row('a', { state: 'failed', stateText: 'Failed', messages: [{ id: 1, direction: 'received', kind: 'failure', text: 'The tests need a database.', at: '' }] }), true), 'Failed');
    assert.equal(rowLine(row('a', { state: 'failed', stateText: 'Checks failed', pullRequest: pullRequest({ ciStatus: 'failing' }) })), 'Checks failed');
    assert.equal(rowLine(row('a', { state: 'done', resultSummary: 'The API pages by cursor.' })), 'The API pages by cursor.');
    assert.equal(rowLine(row('a', { state: 'merged' })), 'Merged');
    assert.equal(rowLine(row('a', { state: 'merged', pullRequest: pullRequest({ state: 'merged' }) })), '3 files, merged');
    assert.equal(rowLine(row('a', { state: 'closed', pullRequest: pullRequest({ state: 'closed' }) })), 'Closed without merging');
    assert.equal(rowLine(row('a', { state: 'stopped' })), 'Build a');
});

test('only the person who is asked reads that a row asks them', () => {
    assert.equal(stateWord(row('a', { state: 'needs_you', stateText: 'Asks you' })), 'Asks you');
    assert.equal(stateWord(row('a', { state: 'needs_you', stateText: 'Pick a page' })), 'Needs you');
    assert.equal(stateWord(row('a', { state: 'waiting', stateText: 'Asks Jane' })), 'Asks Jane');
    assert.equal(stateWord(row('a', { state: 'waiting', stateText: 'Waits for a co-owner: Priya' })), 'Waiting');
    assert.equal(stateWord(row('a', { state: 'checks', stateText: 'Fixing review feedback' })), 'Fixing review feedback');
    assert.equal(stateWord(row('a', { state: 'waiting', stateText: 'Review findings open' })), 'Findings open');
    assert.equal(stateWord(row('a', { state: 'checks', stateText: 'Checks are running' })), 'Checks running');
});

test('a row says who took it over, until the work ended', () => {
    const takenOver = 'You drive this now';

    assert.equal(rowLine(row('a', { state: 'failed', stateText: 'Failed', takenOver })), 'You drive this now. Failed');
    assert.equal(rowLine(row('a', { state: 'waiting', stateText: takenOver, takenOver })), takenOver);
    assert.equal(rowLine(row('a', { state: 'merged', takenOver })), 'Merged');
});

test('only a row that can still change is live', () => {
    assert.deepEqual(['planned', 'starting', 'waiting', 'working', 'needs_you', 'checks', 'ready', 'merged', 'closed', 'failed', 'stopped', 'done'].filter((state) => isLive({ state })), ['starting', 'waiting', 'working', 'needs_you', 'checks']);
    assert.equal(isLive({ state: 'waiting', stateText: 'Asks Jane' }), true);
    assert.equal(isLive({ state: 'waiting', stateText: 'Review findings open' }), false);
    assert.equal(toneOf('needs_you'), 'accent');
    assert.equal(toneOf('failed'), 'fail');
});

test('the order sentence names the next one to merge and gives the reason', () => {
    const rows = [row('Website', { position: 2, why: 'The website links to its new page.' }), row('Dashboard', { position: 1 })];

    assert.equal(orderSentence({ rows }), 'Merge Dashboard first. The website links to its new page.');
    assert.equal(mergeFirstKey({ rows }), 'Dashboard');
    assert.equal(orderSentence({ rows: [...rows.slice(0, 1), row('Dashboard', { position: 1, state: 'merged' }), row('Docs', { position: 3 })] }), 'Merge Website next. The website links to its new page.');
    assert.equal(orderSentence({ rows: [row('a', { position: 1 }), row('b', { position: 2 })] }), 'You can merge them in any order.');
    assert.equal(mergeFirstKey({ rows: [row('a', { position: 1 }), row('b', { position: 2 })] }), null);
    assert.equal(orderSentence({ rows: [row('a'), row('b')] }), null);
});

test('open and draft pull requests are the ones to open, in merge order', () => {
    const rows = [row('b', { position: 2, pullRequest: pullRequest({ state: 'draft' }) }), row('c', { position: 3, pullRequest: pullRequest({ state: 'merged' }) }), row('a', { position: 1, pullRequest: pullRequest() }), row('d', { position: 4 })];

    assert.deepEqual(openPullRequestsOf(rows).map(({ key }) => key), ['a', 'b']);
});

test('a message says what it was, and the last result how long it took', () => {
    const message = (kind, direction) => ({ id: 1, kind, direction, text: '', at: '' });

    assert.equal(messageTitle(message('brief', 'sent'), null), 'Brief sent');
    assert.equal(messageTitle(message('result', 'received'), '1m 31s'), 'Reported back after 1m 31s');
    assert.equal(messageTitle(message('failure', 'received'), '1m 31s'), 'Could not finish');
    assert.equal(messageTitle(message('something-new', 'received'), null), 'Sent a message');
    assert.equal(lastMessage({ messages: [{ ...message('result', 'received'), id: 1 }, { ...message('result', 'received'), id: 2 }] }, 'result').id, 2);
});

test('steps are counted, and a long list keeps the part around the active step', () => {
    const steps = (done, total) => Array.from({ length: total }, (_, index) => ({ title: `Step ${index + 1}`, state: index < done ? 'done' : index === done ? 'active' : 'pending' }));

    assert.equal(stepsWords([]), null);
    assert.equal(stepsWords(steps(4, 6)), 'Plan · 4 of 6 done');
    assert.equal(stepsWords(steps(0, 1)), 'Plan · 0 of 1 done');
    assert.equal(visibleSteps(steps(4, 6)).hidden, 0);
    assert.deepEqual(visibleSteps(steps(12, 30)).steps.map(({ title }) => title), ['Step 11', 'Step 12', 'Step 13', 'Step 14', 'Step 15', 'Step 16', 'Step 17', 'Step 18']);
    assert.equal(visibleSteps(steps(12, 30)).hidden, 22);
    assert.equal(visibleSteps(steps(30, 30)).steps.at(-1).title, 'Step 30');
});

test('each kind of check says what the buttons do and what leaving it out costs', () => {
    assert.equal(checkWords({ kind: 'brief', repo: 'acme/cli' }).send, 'Send and start');
    assert.equal(checkWords({ kind: 'brief', repo: 'acme/cli' }).consequence, 'Yak skips this sub-thread.');
    assert.equal(checkWords({ kind: 'message', repo: 'acme/cli' }).send, 'Send');
    assert.equal(checkWords({ kind: 'message', repo: 'acme/cli' }).title, 'Check the message for acme/cli');
    assert.match(checkWords({ kind: 'message', repo: 'acme/cli' }).consequence, /only drops this message/);
    assert.equal(checkWords({ kind: 'rerun', repo: 'acme/cli' }).send, 'Send and run again');

    for (const kind of ['brief', 'message', 'rerun']) {
        assert.equal(checkWords({ kind, repo: 'acme/cli' }).leaveOut, "Don't send");
    }
});

test('a brief names the repo, and two checks on one row get two labels', () => {
    const words = checkWords({ kind: 'brief', repo: 'acme/cli' });

    assert.equal(words.title, 'Check this brief before Yak starts');
    assert.equal(words.intro, 'Yak wrote this brief from a private thread, and acme/cli is public. What you send can show up in a public pull request, so take out anything private first.');
    assert.equal(checkWords({ kind: 'message', repo: 'acme/cli' }).intro, 'Yak wrote this from a private thread, and acme/cli is public. What you send can show up in a public pull request, so take out anything private first.');
    assert.equal(checkLabel({ kind: 'message', repo: 'acme/cli' }, 0, 1), 'Message for acme/cli');
    assert.equal(checkLabel({ kind: 'brief', repo: 'acme/cli' }, 0, 2), 'Brief 1 of 2 for acme/cli');
    assert.equal(checkLabel({ kind: 'message', repo: 'acme/cli' }, 1, 2), 'Message 2 of 2 for acme/cli');
});

test('a brief that the viewer cannot send names the person who decides', () => {
    const named = checkWords({ kind: 'brief', repo: 'acme/cli' }, { canDrive: false, decider: 'Jane Cooper' });
    const unknown = checkWords({ kind: 'brief', repo: 'acme/cli' }, { canDrive: false, decider: null });

    assert.equal(named.title, 'This brief waits for Jane Cooper');
    assert.equal(named.intro, 'Yak wrote this brief from a private thread, and acme/cli is public. Jane Cooper checks it for private details before Yak starts.');
    assert.equal(unknown.title, 'This brief waits for a person');
    assert.match(unknown.intro, /A person checks it for private details before Yak starts\.$/);
});

test('the length is counted like the server counts it', () => {
    assert.equal(publicTextProblem('😀'.repeat(PUBLIC_TEXT_LIMIT)), null);
    assert.equal(publicTextProblem(`  ${'x'.repeat(PUBLIC_TEXT_LIMIT)}  `), null);
    assert.match(publicTextProblem(`${'😀'.repeat(PUBLIC_TEXT_LIMIT)}!`), /^1 character over the limit/);
});

test('the text can be sent unless it is empty or over the limit', () => {
    assert.equal(publicTextProblem('Retry on 503.'), null);
    assert.equal(publicTextProblem('x'.repeat(PUBLIC_TEXT_LIMIT)), null);
    assert.match(publicTextProblem('  \n '), /Write the text/);
    assert.match(publicTextProblem('x'.repeat(PUBLIC_TEXT_LIMIT + 5)), /^5 characters over the limit of 20,000/);
});

test('a row opens for a text it has not met, and a row the person closed stays closed for the same text', () => {
    const withCheck = (key, id) => row(key, { publicTextChecks: [{ id, kind: 'message', text: 't', repo: 'acme/cli', reason: null, revision: 1 }] });
    const first = openForNewChecks([withCheck('cli', 'a'), row('api')], new Set());

    assert.deepEqual(first.keys, ['cli']);
    assert.deepEqual([...first.known], ['a']);
    assert.deepEqual(openForNewChecks([withCheck('cli', 'a'), row('api')], first.known).keys, []);
    assert.deepEqual(openForNewChecks([withCheck('cli', 'a'), withCheck('api', 'b')], first.known).keys, ['api']);
});

test('a fixed step loses its marker in any case and with trailing punctuation', () => {
    assert.deepEqual(splitFixedStep('The note shows (fixed)'), { title: 'The note shows', isFixed: true });
    assert.deepEqual(splitFixedStep('The note shows (Fixed).  '), { title: 'The note shows', isFixed: true });
    assert.deepEqual(splitFixedStep('The note shows'), { title: 'The note shows', isFixed: false });
    assert.deepEqual(splitFixedStep('Fixed rows (fixed) stay'), { title: 'Fixed rows (fixed) stay', isFixed: false });
});
