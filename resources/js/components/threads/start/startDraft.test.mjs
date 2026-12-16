import assert from 'node:assert/strict';
import { test } from 'node:test';
import { EMPTY_DRAFT, isEmptyDraft, parseStartDraft, restoreStartDraft } from './startDraft.ts';

const options = { repos: ['acme/app', 'acme/site', 'acme/docs'], accountIds: ['1', '2'], defaultRepo: 'acme/app', noRepository: 'workspace' };
const draft = (fields) => ({ ...EMPTY_DRAFT, ...fields });

test('reads a stored draft and drops what does not fit its shape', () => {
    const raw = JSON.stringify({ description: 'Fix it', repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/docs', role: 'context' }, { repo: 'x' }, 3], claudeAccountId: '2', model: 'opus', effort: 7 });

    assert.deepEqual(parseStartDraft(raw), draft({ description: 'Fix it', repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/docs', role: 'context' }], claudeAccountId: '2', model: 'opus' }));
    assert.deepEqual(parseStartDraft('not json'), EMPTY_DRAFT);
    assert.deepEqual(parseStartDraft('[1]'), EMPTY_DRAFT);
});

test('a prompt saved by the earlier version is kept', () => {
    assert.equal(parseStartDraft(null, 'Old prompt').description, 'Old prompt');
    assert.equal(parseStartDraft(JSON.stringify({ description: 'New' }), 'Old prompt').description, 'New');
});

test('a draft with only defaults is empty', () => {
    assert.equal(isEmptyDraft(draft({ description: '  ' })), true);
    assert.equal(isEmptyDraft(draft({ repo: 'acme/site' })), false);
    assert.equal(isEmptyDraft(draft({ mode: 'research' })), false);
});

test('restores the picked repository, extras, mode, account and model', () => {
    const restored = restoreStartDraft(draft({ repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/docs', role: 'context' }], claudeAccountId: '2', model: 'opus', effort: 'high' }), options);

    assert.deepEqual(restored, { repo: 'acme/site', mode: 'research', repositories: [{ repo: 'acme/docs', role: 'context' }], claude_account_id: '2', model: 'opus', effort: 'high' });
});

test('falls back to the defaults for an empty draft', () => {
    assert.deepEqual(restoreStartDraft(EMPTY_DRAFT, options), { repo: 'acme/app', mode: 'fix', repositories: [], claude_account_id: '', model: null, effort: null });
    assert.equal(restoreStartDraft(EMPTY_DRAFT, { ...options, defaultRepo: null }).repo, '');
});

test('a repository or account that is gone falls back to the default', () => {
    const restored = restoreStartDraft(draft({ repo: 'acme/gone', repositories: [{ repo: 'acme/docs', role: 'changes' }], claudeAccountId: '9', model: 'opus' }), options);

    assert.equal(restored.repo, 'acme/app');
    assert.deepEqual(restored.repositories, []);
    assert.equal(restored.claude_account_id, '');
    assert.equal(restored.model, null);
});

test('keeps a thread without a repository', () => {
    assert.equal(restoreStartDraft(draft({ repo: 'workspace' }), options).repo, 'workspace');
});

test('a repository the dialog was opened for wins over the stored one, and drops the stored extras', () => {
    const restored = restoreStartDraft(draft({ repo: 'acme/site', repositories: [{ repo: 'acme/docs', role: 'changes' }] }), { ...options, initialRepository: 'acme/app' });

    assert.equal(restored.repo, 'acme/app');
    assert.deepEqual(restored.repositories, []);
});

test('extras next to the default repository survive, without the primary itself', () => {
    const restored = restoreStartDraft(draft({ repositories: [{ repo: 'acme/docs', role: 'changes' }, { repo: 'acme/app', role: 'changes' }] }), options);

    assert.deepEqual(restored.repositories, [{ repo: 'acme/docs', role: 'changes' }]);
});
