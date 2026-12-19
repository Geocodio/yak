import assert from 'node:assert/strict';
import test from 'node:test';
import { buildBoxes, buildEdges, eventPhrase, firstLine, needsYou, repositoriesText, sentenceParts, stepLabel, writeGroups } from './boardModel.ts';

const card = { id: 'a1', name: 'Trim CI', prompt: 'Find the slowest part of CI and make it faster. One idea per thread.', trigger: 'time', schedule: { every: 'weekday', at: '06:00' }, timezone: 'UTC', check: null, eventTrigger: null, repositoryMode: 'list', repositories: ['acme/geocodio', 'acme/atlas'], repositoryNotes: {}, startMode: 'draft', outcomes: { close_own: 'by_itself', mockup: 'draft' }, steps: [{ step: 'ci_timing', settings: {} }], tell: [{ id: 1, name: 'Mathias' }], allowedWrites: ['github.add_label', 'github.comment'], dailyLimit: 4 };
const guardrails = { values: { threads_per_run: 3 }, defaults: {}, ceilings: {}, overrides: {}, customized: [], prBudgets: {} };
const counts = { days: 14, runs: 11, wentOn: 7, stopped: 4, started: 6, pullRequests: 6, merged: 4, open: 1, closed: 1, asked: 1, memoryRuns: 5, memoryPeople: ['Mathias'] };

test('the board has the inputs, the check, the prompt, memory and the outputs, with Never last', () => {
    const boxes = buildBoxes(card, guardrails, counts);
    assert.deepEqual(boxes.map((box) => box.id), ['when', 'where', 'reads', 'gate', 'prompt', 'mem', 'threads', 'tell', 'ask', 'writes:github', 'outcomes', 'never']);
});

test('without steps there is no check and no reads box, and a prompt takes the lines of the inputs', () => {
    const boxes = buildBoxes({ ...card, steps: [], allowedWrites: [], outcomes: {} }, guardrails, counts);
    assert.deepEqual(boxes.map((box) => box.id), ['when', 'where', 'prompt', 'mem', 'threads', 'tell', 'ask', 'never']);
    const edges = buildEdges(boxes, counts);
    assert.deepEqual(edges.filter((edge) => edge.to === 'prompt').map((edge) => edge.from), ['when', 'where']);
});

test('the counts of the last days sit on the boxes and the edges, and wait while they load', () => {
    const boxes = buildBoxes(card, guardrails, counts);
    assert.equal(boxes.find((box) => box.id === 'when').sub, '11 runs');
    assert.equal(boxes.find((box) => box.id === 'gate').sub, 'Stopped 4 runs before they cost anything');
    assert.deepEqual(boxes.find((box) => box.id === 'threads').chips.map((chip) => chip.label), ['4 merged', '1 open', '1 closed']);
    assert.equal(boxes.find((box) => box.id === 'mem').sub, 'Read first, updated after. Changed by 5 runs and Mathias.');
    const edges = buildEdges(boxes, counts);
    assert.equal(edges.find((edge) => edge.to === 'prompt' && edge.from === 'gate').label, '7 went on');
    assert.equal(edges.find((edge) => edge.to === 'threads').label, '6 PRs');
    const loading = buildBoxes(card, guardrails, undefined);
    assert.equal(loading.find((box) => box.id === 'when').sub, null);
    assert.equal(loading.find((box) => box.id === 'threads').chips, undefined);
});

test('the level chip of threads follows the start mode and a mode of never switches the box off', () => {
    const level = (startMode) => buildBoxes({ ...card, startMode }, guardrails, counts).find((box) => box.id === 'threads');
    assert.equal(level('draft').level.label, 'Asks first');
    assert.equal(level('by_itself').level.label, 'By itself');
    assert.equal(level('never').isOff, true);
});

test('never is drawn with a dashed edge, the rest with live ones', () => {
    const edges = buildEdges(buildBoxes(card, guardrails, counts), counts);
    assert.equal(edges.find((edge) => edge.to === 'never').style, 'off');
    assert.equal(edges.find((edge) => edge.to === 'ask').style, 'live');
    assert.equal(edges.find((edge) => edge.to === 'mem').shape, 'pair');
});

test('write tools group by connection', () => {
    assert.deepEqual(writeGroups(['github.add_label', 'github.comment', 'slack.post']), [{ slug: 'github', tools: ['add_label', 'comment'] }, { slug: 'slack', tools: ['post'] }]);
});

test('texts: repositories, events, steps and the first line of a prompt', () => {
    assert.equal(repositoriesText(card), 'geocodio, atlas');
    assert.equal(repositoriesText({ repositoryMode: 'all', repositories: [] }), 'All repositories');
    assert.equal(repositoriesText({ repositoryMode: 'list', repositories: ['a/1', 'a/2', 'a/3', 'a/4', 'a/5'] }), '1, 2, 3 and 2 more');
    assert.equal(eventPhrase(['pull_request.merged', 'ci.failed_default_branch']), 'a pull request is merged or CI fails on the default branch');
    assert.equal(stepLabel('ci_timing'), 'CI timing per job');
    assert.equal(stepLabel('my_step'), 'My step');
    assert.equal(firstLine('Find it. Then more.\nSecond line'), 'Find it.');
    assert.ok(firstLine('x'.repeat(300)).length <= 110);
});

test('the card reads as one sentence', () => {
    const text = sentenceParts(card, guardrails, { zone: 'UTC', locale: 'en-US' }).map((part) => part.text).join('');
    assert.match(text, /^When it's .*weekday.*in geocodio, atlas, find the slowest part of CI and make it faster, and it may draft up to 3 fix threads for you to start\.$/i);
    const never = sentenceParts({ ...card, startMode: 'never' }, guardrails).map((part) => part.text).join('');
    assert.ok(!never.includes('may'));
});

test('what waits for a person is counted and named', () => {
    const asking = { id: 1, isAsking: true };
    const result = needsYou([asking, { id: 2, isAsking: false }], [{ id: 'd1' }, { id: 'd2' }], []);
    assert.equal(result.total, 3);
    assert.equal(result.label, '1 question, 2 drafts for you');
    assert.equal(needsYou([], [], []).label, '');
});
