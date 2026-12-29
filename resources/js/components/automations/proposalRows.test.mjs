import assert from 'node:assert/strict';
import { test } from 'node:test';
import { evidenceRef, humanize, proposalRows, wantedWrites } from './proposalRows.ts';

const base = { what: 'Find the slowest part of CI.', triggerText: null, schedule: { every: 'weekday', at: '06:00' }, timezone: 'UTC', tellsOthers: [], repositories: [], proposal: null, currentRules: null };

test('an old draft shows when, and what it does, and nothing else', () => {
    const rows = proposalRows(base);

    assert.deepEqual(rows.map((row) => row.key), ['when', 'does']);
    assert.equal(rows[1].items[0].text, 'Find the slowest part of CI.');
});

test('a proposal shows each field with its reason', () => {
    const rows = proposalRows({
        ...base,
        tellsOthers: ['Sam'],
        proposal: {
            schedule: { value: null, reason: 'CI config changes a few times a week.' },
            repos: { value: { mode: 'list', slugs: ['acme/web', 'acme/api'] }, reason: 'Both have CI.' },
            steps: { value: [{ step: 'ci_timing', settings: {}, reason: 'Skips the run when nothing got slower.' }], reason: null },
            outcomes: { value: [{ level: 'inside_yak', kind: 'fix_thread', mode: 'draft', reason: null }, { level: 'team_tools', kind: 'github_label', mode: 'by_itself', reason: 'To mark its pull requests.' }], reason: null },
            guardrails: { value: { threads_per_run: 1, start_mode: 'draft', unknown: 3 }, reason: 'Start small.' },
            memory: { value: 'Baseline: 14m 20s\nSlowest: lint', reason: 'So run 1 does not measure from zero.' },
        },
    });
    const byKey = Object.fromEntries(rows.map((row) => [row.key, row]));

    assert.deepEqual(rows.map((row) => row.key), ['when', 'in', 'does', 'steps', 'outcomes', 'limits', 'memory', 'tell']);
    assert.equal(byKey.when.items[0].reason, 'CI config changes a few times a week.');
    assert.equal(byKey.in.items[0].text, 'acme/web, acme/api');
    assert.equal(byKey.steps.items[0].text, 'Ci timing');
    assert.deepEqual(byKey.outcomes.items.map((entry) => [entry.tag, entry.isAsk]), [['Inside Yak', false], ['Team tools', true]]);
    assert.equal(byKey.outcomes.items[0].text, 'Fix thread: drafts it for you to start');
    assert.deepEqual(byKey.limits.items.map((entry) => entry.text), ['Starts at most 1 thread a run', 'Drafts threads for you to start']);
    assert.equal(byKey.limits.items[0].reason, 'Start small.');
    assert.equal(byKey.memory.items[0].preview, 'Baseline: 14m 20s\nSlowest: lint');
    assert.equal(byKey.tell.items[0].text, 'You and Sam');
});

test('a paused automation shows what it does now, without a level or a reason', () => {
    const rows = proposalRows({
        ...base,
        currentRules: {
            repos: { value: { mode: 'all', slugs: [] }, reason: null },
            steps: { value: [{ step: 'ci_timing', reason: null }], reason: null },
            outcomes: { value: [{ level: null, kind: 'branch_pushes', mode: 'draft', reason: null }], reason: null },
            guardrails: { value: { runs_per_day: 2, start_mode: 'draft' }, reason: null },
        },
    });

    assert.deepEqual(rows.map((row) => [row.key, row.items.map((entry) => entry.text)]).filter(([key]) => key !== 'when' && key !== 'does'), [
        ['in', ['Every repository']],
        ['steps', ['Ci timing']],
        ['outcomes', ['Branch pushes: drafts it for you to start']],
        ['limits', ['Runs at most 2 times a day', 'Drafts threads for you to start']],
    ]);
    assert.deepEqual(rows.find((row) => row.key === 'outcomes').items[0], { text: 'Branch pushes: drafts it for you to start', reason: null, tag: null, isAsk: false, preview: null });
});

test('every repository is said as such, and a repository on the card shows without a proposal', () => {
    assert.equal(proposalRows({ ...base, proposal: { repos: { value: { mode: 'all', slugs: [] }, reason: null } } })[1].items[0].text, 'Every repository');
    assert.equal(proposalRows({ ...base, repositories: ['acme/web'] })[1].items[0].text, 'acme/web');
});

test('write tools that were asked for are named by the connection that has them, with the reason', () => {
    const tools = [{ name: 'github.add_label', label: 'Add label', connection: 'GitHub' }];
    const wanted = wantedWrites({ write_tools_wanted: { value: [{ name: 'github.add_label', reason: 'To label its pull requests.' }, { name: 'slack.post_message', reason: null }], reason: null } }, tools);

    assert.deepEqual(wanted, [
        { name: 'github.add_label', label: 'Add label', connection: 'GitHub', reason: 'To label its pull requests.' },
        { name: 'slack.post_message', label: 'Post message', connection: 'Slack', reason: null },
    ]);
    assert.deepEqual(wantedWrites(null, tools), []);
});

test('small helpers say names and links as words', () => {
    assert.equal(humanize('start_mode'), 'Start mode');
    assert.equal(evidenceRef('https://www.github.com/acme/web/actions'), 'github.com/acme/web/actions');
});
