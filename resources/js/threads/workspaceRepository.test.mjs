import assert from 'node:assert/strict';
import { test } from 'node:test';
import { isWithoutRepository, shownRepository } from './workspaceRepository.ts';

const workspace = { repo: 'workspace', repositories: [{ repo: 'workspace', role: 'primary', setupStatus: 'ready' }] };

test('a workspace thread with no repository shows none', () => {
    assert.equal(shownRepository(workspace), null);
    assert.equal(isWithoutRepository(workspace), true);
});

test('the first repository that joined stands in for the workspace', () => {
    const joined = { ...workspace, repositories: [...workspace.repositories, { repo: 'acme/site', role: 'changes', setupStatus: 'ready' }] };
    assert.equal(shownRepository(joined), 'acme/site');
    assert.equal(isWithoutRepository(joined), false);
});

test('an ordinary thread shows its repository', () => {
    const ordinary = { repo: 'acme/site', repositories: [{ repo: 'acme/site', role: 'primary', setupStatus: 'ready' }] };
    assert.equal(shownRepository(ordinary), 'acme/site');
    assert.equal(isWithoutRepository(ordinary), false);
});
