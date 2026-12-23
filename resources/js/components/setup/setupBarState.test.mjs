import assert from 'node:assert/strict';
import { test } from 'node:test';
import { resolveSetupBar } from './setupBarState.ts';

const setup = (overrides = {}) => ({ hasOwnAccount: true, brokenAccount: null, hasDevice: true, needsYakAccount: false, hasLinkedGitHub: true, opensPullRequestsAsYou: true, ...overrides });

test('nothing left means no bar, and guests get none', () => {
    assert.equal(resolveSetupBar(setup(), []), null);
    assert.equal(resolveSetupBar(null, []), null);
});

test('each row of the table', () => {
    assert.equal(resolveSetupBar(setup({ needsYakAccount: true }), []), 'yak-account');
    assert.equal(resolveSetupBar(setup({ brokenAccount: { id: 1, name: 'Personal' } }), []), 'broken-account');
    assert.equal(resolveSetupBar(setup({ hasOwnAccount: false, hasDevice: false }), []), 'both');
    assert.equal(resolveSetupBar(setup({ hasDevice: false }), []), 'teleport');
    assert.equal(resolveSetupBar(setup({ hasOwnAccount: false }), []), 'claude');
});

test('the order puts the Yak account first, then a broken account', () => {
    const everything = setup({ needsYakAccount: true, brokenAccount: { id: 1, name: 'Personal' }, hasOwnAccount: true, hasDevice: false });
    assert.equal(resolveSetupBar(everything, []), 'yak-account');
    assert.equal(resolveSetupBar({ ...everything, needsYakAccount: false }, []), 'broken-account');
});

test('dismissal hides only its own neutral state', () => {
    const bothMissing = setup({ hasOwnAccount: false, hasDevice: false });
    assert.equal(resolveSetupBar(bothMissing, ['both']), null);
    assert.equal(resolveSetupBar(bothMissing, ['teleport']), 'both');
    assert.equal(resolveSetupBar(setup({ hasDevice: false }), ['both']), 'teleport');
});

test('the warn states ignore dismissal', () => {
    assert.equal(resolveSetupBar(setup({ needsYakAccount: true }), ['yak-account', 'both', 'teleport', 'claude']), 'yak-account');
    assert.equal(resolveSetupBar(setup({ brokenAccount: { id: 1, name: 'x' } }), ['broken-account']), 'broken-account');
});

test('connecting GitHub comes first, and reconnecting it after the account states', () => {
    const reconnect = setup({ hasLinkedGitHub: true, opensPullRequestsAsYou: false, hasOwnAccount: false, hasDevice: false });
    assert.equal(resolveSetupBar(reconnect, []), 'github-reconnect');
    assert.equal(resolveSetupBar({ ...reconnect, brokenAccount: { id: 1, name: 'x' } }, []), 'broken-account');
    assert.equal(resolveSetupBar({ ...reconnect, needsYakAccount: true }, []), 'yak-account');

    const connect = setup({ hasLinkedGitHub: false, opensPullRequestsAsYou: false, hasDevice: false });
    assert.equal(resolveSetupBar(connect, []), 'github-connect');
    assert.equal(resolveSetupBar({ ...connect, brokenAccount: { id: 1, name: 'x' } }, []), 'github-connect');
    assert.equal(resolveSetupBar({ ...connect, needsYakAccount: true }, []), 'github-connect');
});

test('only the prompt to reconnect can be dismissed: without a GitHub account nothing else works', () => {
    const reconnect = setup({ opensPullRequestsAsYou: false });
    const connect = setup({ hasLinkedGitHub: false, opensPullRequestsAsYou: false });
    assert.equal(resolveSetupBar(reconnect, ['github-reconnect']), null);
    assert.equal(resolveSetupBar(reconnect, ['github-connect']), 'github-reconnect');
    assert.equal(resolveSetupBar(connect, ['github-connect', 'github-reconnect']), 'github-connect');
});

test('a desktop session skips the GitHub prompts and falls through to the other rows', () => {
    const connect = setup({ hasLinkedGitHub: false, opensPullRequestsAsYou: false, hasDevice: false });
    assert.equal(resolveSetupBar(connect, [], true), 'teleport');
    assert.equal(resolveSetupBar(setup({ opensPullRequestsAsYou: false }), [], true), null);
    assert.equal(resolveSetupBar({ ...connect, needsYakAccount: true }, [], true), 'yak-account');
});
