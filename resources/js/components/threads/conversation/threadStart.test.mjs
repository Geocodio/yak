import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setupSeconds, threadSetup, waitingView } from './threadStart.ts';

const sent = '2026-12-15T10:00:00.000Z';
const at = (seconds) => new Date(Date.parse(sent) + seconds * 1000).toISOString();
const event = (step, seconds, branch = null) => ({ at: at(seconds), data: { step, branch } });
const setup = (overrides) => threadSetup({ events: [], requestSentAt: sent, isRequestRead: false, isAnswered: false, answeredAt: null, fallbackBranch: null, ...overrides });

test('a new request starts the sandbox before any setup step arrives', () => {
    const result = setup({});

    assert.equal(result.current, 'Starting a sandbox');
    assert.deepEqual(result.steps.map((step) => step.state), ['current', 'upcoming', 'upcoming']);
    assert.equal(result.startedAt, sent);
});

test('a read request means Claude has it, even without setup steps', () => {
    assert.equal(setup({ isRequestRead: true }).current, 'Claude is reading your request');
});

test('each step names the branch it works on, and earlier steps are done', () => {
    const result = setup({ events: [event('sandbox', 1), event('checkout', 3.4, 'main')] });

    assert.equal(result.current, 'Checking out main');
    assert.deepEqual(
        result.steps.map((step) => [step.state, step.label]),
        [
            ['done', 'Sandbox ready'],
            ['current', 'Checking out main'],
            ['upcoming', 'Claude is reading your request'],
        ],
    );
});

test('once Claude answers, the setup is ready and measured from the sandbox step', () => {
    const result = setup({ events: [event('sandbox', 1), event('checkout', 3.4, 'main'), event('agent', 6.2, 'yak/fix-footer-links')], isAnswered: true, answeredAt: at(9.6) });

    assert.equal(result.current, null);
    assert.equal(result.readyMs, 8600);
    assert.equal(result.branch, 'yak/fix-footer-links');
    assert.deepEqual(
        result.steps.map((step) => [step.label, step.durationMs]),
        [
            ['Sandbox ready', 2400],
            ['On yak/fix-footer-links', 2800],
            ['Claude answered', 3400],
        ],
    );
});

test('a workspace checks nothing out, so it has no checkout step', () => {
    const waiting = setup({ events: [event('sandbox', 1), event('agent', 2.2, null)] });
    const ready = setup({ events: [event('sandbox', 1), event('agent', 2.2, null)], isAnswered: true, answeredAt: at(4.5) });

    assert.equal(waiting.current, 'Claude is reading your request');
    assert.deepEqual(waiting.steps.map((step) => step.key), ['sandbox', 'agent']);
    assert.deepEqual(ready.steps.map((step) => [step.label, step.durationMs]), [['Sandbox ready', 1200], ['Claude answered', 2300]]);
    assert.equal(ready.readyMs, 3500);
});

test('a retried setup starts again at its last sandbox step, and a request long before it does not count', () => {
    const result = setup({ events: [event('sandbox', 1), event('checkout', 2, 'main'), event('sandbox', 70)], isAnswered: false });

    assert.equal(result.current, 'Starting a sandbox');
    assert.equal(result.startedAt, at(70));
});

test('without setup steps a finished setup has no length to show', () => {
    assert.equal(setup({ isAnswered: true, answeredAt: at(9) }).readyMs, null);
});

const view = (overrides) => waitingView({ hasEntries: true, pending: null, hasAnswer: true, working: false, isQueued: false, otherwiseShown: false, isLive: false, runningSince: null, sandboxState: 'running', lastPersonSentAt: null, now: Date.parse(sent) + 2000, ...overrides });

test('the first turn of a thread shows the setup band, never a queue', () => {
    assert.deepEqual(view({ hasAnswer: false, pending: { sentAt: sent }, isQueued: true }), { kind: 'setup' });
    assert.deepEqual(view({ hasAnswer: false, working: true }), { kind: 'setup' });
    // A reply during a running turn that has written nothing yet is not the first setup.
    assert.deepEqual(view({ hasAnswer: false, isOpeningRequest: false, working: true, pending: { sentAt: sent }, runningSince: '2026-01-01T00:00:00Z' }), { kind: 'queued', since: sent });
});

test('a card that explains the wait speaks for itself', () => {
    assert.equal(view({ hasAnswer: false, pending: { sentAt: sent }, otherwiseShown: true }), null);
});

test('a reply is queued only behind a turn that began before it', () => {
    assert.deepEqual(view({ pending: { sentAt: sent }, working: true, runningSince: at(-30) }), { kind: 'queued', since: sent });
    assert.deepEqual(view({ pending: { sentAt: sent }, working: true, runningSince: at(0.2) }), { kind: 'thinking', since: sent });
});

test('a reply is quiet for a moment, then names the sleeping sandbox', () => {
    assert.deepEqual(view({ pending: { sentAt: sent }, sandboxState: 'paused', now: Date.parse(sent) + 300 }), { kind: 'sent', since: sent });
    assert.deepEqual(view({ pending: { sentAt: sent }, sandboxState: 'running', now: Date.parse(sent) + 300 }), { kind: 'sent', since: sent });
    assert.deepEqual(view({ pending: { sentAt: sent }, sandboxState: 'paused', now: Date.parse(sent) + 600 }), { kind: 'waking', since: sent });
    assert.deepEqual(view({ pending: { sentAt: sent }, sandboxState: 'running', now: Date.parse(sent) + 5000 }), { kind: 'thinking', since: sent });
    // This computer's clock runs behind the server's.
    assert.deepEqual(view({ pending: { sentAt: sent }, sandboxState: 'paused', now: Date.parse(sent) - 60_000 }), { kind: 'waking', since: sent });
});

test('a request that waits for a worker is not called queued', () => {
    assert.deepEqual(view({ isQueued: true }), { kind: 'thinking', since: null });
});

test('a running turn thinks between steps and is quiet while a step runs', () => {
    assert.deepEqual(view({ working: true, lastPersonSentAt: sent }), { kind: 'thinking', since: sent });
    assert.equal(view({ working: true, isLive: true }), null);
    assert.equal(view({}), null);
});

test('setup lengths read in tenths of a second, minutes above', () => {
    assert.equal(setupSeconds(9600), '9.6 s');
    assert.equal(setupSeconds(72_000), '1m 12s');
});
