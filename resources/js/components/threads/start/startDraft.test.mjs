import assert from 'node:assert/strict';
import { test } from 'node:test';
import { EMPTY_DRAFT, accountMismatches, draftOfForm, isEmptyDraft, onRepository, parseStartDraft, restoreStartDraft, withLastPicks } from './startDraft.ts';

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

const formOf = (fields) => ({ description: 'Fix it', repo: 'acme/site', mode: 'fix', repositories: [], claude_account_id: '', model: null, effort: null, ...fields });

test('stores the picks, with defaults as null', () => {
    assert.deepEqual(draftOfForm(formOf({ mode: 'research', claude_account_id: '2', model: 'opus' }), { defaultRepo: 'acme/app', saved: EMPTY_DRAFT }), draft({ description: 'Fix it', repo: 'acme/site', mode: 'research', claudeAccountId: '2', model: 'opus' }));
    assert.equal(draftOfForm(formOf({ repo: 'acme/app' }), { defaultRepo: 'acme/app', saved: EMPTY_DRAFT }).repo, null);
});

test('leaves out an extra repository Yak cannot reach', () => {
    const stored = draftOfForm(formOf({ repositories: [{ repo: 'acme/docs', role: 'context' }, { repo: 'acme/secret', role: 'changes', blocked: 'No access.' }] }), { defaultRepo: 'acme/app', saved: EMPTY_DRAFT });

    assert.deepEqual(stored.repositories, [{ repo: 'acme/docs', role: 'context' }]);
});

test('a form on the repository it was opened for keeps the repositories picked earlier', () => {
    const saved = draft({ repo: 'acme/site', repositories: [{ repo: 'acme/docs', role: 'changes' }] });
    const options = { defaultRepo: 'acme/app', initialRepository: 'acme/api', saved };

    const onInitial = draftOfForm(formOf({ repo: 'acme/api', description: 'New text' }), options);
    assert.equal(onInitial.repo, 'acme/site');
    assert.deepEqual(onInitial.repositories, saved.repositories);
    assert.equal(onInitial.description, 'New text');

    assert.equal(draftOfForm(formOf({ repo: 'acme/app' }), options).repo, null);
    assert.deepEqual(draftOfForm(formOf({ repo: 'acme/site' }), options).repositories, []);
});

test('a draft starts from the last picks once, keeps a field put back on the default, and takes newer picks', () => {
    const last = { repo: 'acme/site', repositories: [{ repo: 'acme/docs', role: 'context' }] };
    const basedOn = JSON.stringify(last);

    assert.deepEqual(withLastPicks(EMPTY_DRAFT, last), draft({ ...last, basedOn }));
    assert.deepEqual(withLastPicks(draft({ description: 'Next', basedOn }), last), draft({ description: 'Next', basedOn }));
    const newer = { repo: 'acme/docs', repositories: [] };
    assert.deepEqual(withLastPicks(draft({ description: 'Next', repo: 'acme/site', claudeAccountId: '2', model: 'opus', basedOn }), newer), draft({ description: 'Next', ...newer, basedOn: JSON.stringify(newer) }));
    // Opening and closing the form stores the picks with their stamp, so it does not count as a draft of its own later.
    const stored = parseStartDraft(JSON.stringify(draftOfForm({ description: '', repo: 'acme/site', mode: 'fix', repositories: last.repositories, claude_account_id: '', model: null, effort: null }, { defaultRepo: 'acme/app', saved: withLastPicks(EMPTY_DRAFT, last) })));
    assert.equal(stored.basedOn, basedOn);
    assert.deepEqual(withLastPicks(EMPTY_DRAFT, null), EMPTY_DRAFT);
    assert.deepEqual(restoreStartDraft(withLastPicks(EMPTY_DRAFT, last), options), { repo: 'acme/site', mode: 'fix', repositories: [{ repo: 'acme/docs', role: 'context' }], claude_account_id: '', model: null, effort: null });
});

test('a draft of the earlier version keeps its own picks, without the account that came from the last thread', () => {
    const last = { repo: 'acme/site', repositories: [] };
    const basedOn = JSON.stringify(last);
    const earlier = (claudeAccountId) => JSON.stringify({ ...last, claudeAccountId });
    const own = { description: 'Half typed', repo: 'acme/docs', claudeAccountId: '2', model: 'opus' };

    assert.deepEqual(withLastPicks(draft({ ...own, basedOn: earlier('2') }), last), draft({ description: 'Half typed', repo: 'acme/docs', basedOn }));
    assert.deepEqual(withLastPicks(draft({ ...own, basedOn: earlier(null) }), last), draft({ ...own, basedOn }));
    assert.equal(withLastPicks(draft({ ...own, basedOn: 'not json' }), last).repo, 'acme/site');
});

test('another repository drops the account picked by hand, and the same one keeps it', () => {
    const form = formOf({ claude_account_id: '2', repositories: [{ repo: 'acme/docs', role: 'context' }] });

    assert.deepEqual(onRepository(form, 'acme/docs'), { ...form, repo: 'acme/docs', repositories: [], claude_account_id: '' });
    assert.equal(onRepository(form, 'acme/site'), form);
});

test('another repository drops a model only together with the account it was picked for', () => {
    const picked = { model: 'opus', effort: 'high' };

    assert.deepEqual(onRepository(formOf({ claude_account_id: '2', ...picked }), 'acme/docs'), formOf({ repo: 'acme/docs' }));
    assert.deepEqual(onRepository(formOf(picked), 'acme/docs'), formOf({ repo: 'acme/docs', ...picked }));
});

test('an account picked for one repository never reaches another through the draft', () => {
    const saved = draft({ repo: 'acme/site', claudeAccountId: '2' });

    assert.equal(restoreStartDraft(saved, { ...options, initialRepository: 'acme/app' }).claude_account_id, '');
    assert.equal(draftOfForm(formOf({ repo: 'acme/app', claude_account_id: '1' }), { defaultRepo: 'acme/app', initialRepository: 'acme/app', saved }).claudeAccountId, '2');
    assert.equal(draftOfForm(formOf({ claude_account_id: '1' }), { defaultRepo: 'acme/app', initialRepository: 'acme/site', saved }).claudeAccountId, '1');
});

test('a form opened for another repository keeps the stored account together with its model', () => {
    const saved = draft({ repo: 'acme/site', claudeAccountId: '2', model: 'opus', effort: 'high' });
    const form = formOf({ ...restoreStartDraft(saved, { ...options, initialRepository: 'acme/app' }), description: '' });

    assert.deepEqual([form.claude_account_id, form.model, form.effort], ['', null, null]);
    assert.deepEqual(draftOfForm(form, { defaultRepo: 'acme/app', initialRepository: 'acme/app', saved }), saved);
});

test('names the repositories that are set to run on another account', () => {
    const picker = {
        accounts: [{ id: 1 }, { id: 2 }],
        defaultsByRepo: { 'acme/app': { accountId: 1, brokenDefaultAccountId: null }, 'acme/site': { accountId: 2, brokenDefaultAccountId: null }, 'acme/docs': { accountId: 2, brokenDefaultAccountId: 9 } },
    };
    const found = (repos, used) => accountMismatches(picker, repos, used).map(({ account, repos: set }) => [account.id, set]);

    assert.deepEqual(found(['acme/app', 'acme/site'], 1), [[2, ['acme/site']]]);
    assert.deepEqual(found(['acme/app'], 1), []);
    assert.deepEqual(found(['acme/docs', 'acme/unknown', ''], 1), []);
});

test('an idea is kept, with the repository picked for another mode', () => {
    const offers = { repos: ['acme/app'], accountIds: [], defaultRepo: null, noRepository: 'workspace' };
    const form = { description: 'What if', repo: 'acme/app', mode: 'idea', repositories: [], claude_account_id: '', model: null, effort: null };
    const draft = parseStartDraft(JSON.stringify(draftOfForm(form, { defaultRepo: null, saved: EMPTY_DRAFT })));

    assert.equal(draft.mode, 'idea');
    assert.deepEqual([restoreStartDraft(draft, offers).mode, restoreStartDraft(draft, offers).repo], ['idea', 'acme/app']);
    assert.equal(restoreStartDraft(draft, { ...offers, initialRepository: 'acme/app' }).mode, 'fix');
    // Somebody without access to a repository gets the form without one, which suits an idea.
    assert.equal(restoreStartDraft(draft, { ...offers, initialRepository: 'workspace' }).mode, 'idea');
    assert.equal(restoreStartDraft(EMPTY_DRAFT, { ...offers, initialMode: 'idea' }).mode, 'idea');
});
