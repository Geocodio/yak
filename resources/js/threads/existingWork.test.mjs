import assert from 'node:assert/strict';
import { test } from 'node:test';
import { addedPullRequestLink, groupOpenWork, ownPullRequestLine, pullRequestLine, pullRequestLinksIn, startWorkLabel, workNote } from './existingWork.ts';

const pullRequest = (change = {}) => ({ repo: 'acme/website', number: 482, title: 'Add saved views', url: '', branch: 'feat/saved-views', isDraft: false, isMine: true, isFork: false, author: 'dana', failedChecks: 0, thread: null, ...change });

test('finds links to pull requests and nothing else', () => {
    assert.deepEqual(pullRequestLinksIn('See https://github.com/acme/website/pull/482/files#diff-1 and https://github.com/acme/my.app/pull/7?x=1.'), [{ repo: 'acme/website', number: 482 }, { repo: 'acme/my.app', number: 7 }]);
    assert.deepEqual(pullRequestLinksIn('https://github.com/acme/website/issues/482 https://example.com/acme/website/pull/1 https://github.com/acme/website/pull/new'), []);
});

test('gives only a link that the text did not have before', () => {
    const link = 'https://github.com/acme/website/pull/482';
    assert.deepEqual(addedPullRequestLink('Fix ', `Fix ${link}`), { repo: 'acme/website', number: 482 });
    assert.equal(addedPullRequestLink(link, `${link} and the footer`), null);
    assert.deepEqual(addedPullRequestLink(link, `${link} https://github.com/acme/website/pull/48`), { repo: 'acme/website', number: 48 });
});

test('groups the work and filters it by title, number, branch and author', () => {
    const list = { defaultBranch: 'main', hasMore: false, pullRequests: [pullRequest(), pullRequest({ number: 475, title: 'Move emails', branch: 'emails', isMine: false, author: 'sam' })], branches: [{ name: 'spike/search', thread: null }] };
    const numbers = (query) => { const { mine, others, branches } = groupOpenWork(list, query); return [mine.map((item) => item.number), others.map((item) => item.number), branches.length]; };

    assert.deepEqual(numbers(''), [[482], [475], 1]);
    assert.deepEqual(numbers('#482'), [[482], [], 0]);
    assert.deepEqual(numbers('EMAILS'), [[], [475], 0]);
    assert.deepEqual(numbers('sam'), [[], [475], 0]);
    assert.deepEqual(numbers(' spike '), [[], [], 1]);
});

test('describes a pull request in one line', () => {
    assert.equal(pullRequestLine(pullRequest()), '#482, feat/saved-views');
    assert.equal(pullRequestLine(pullRequest({ isMine: false, isFork: true })), '#482, Yak cannot push to a fork, by dana');
    assert.equal(ownPullRequestLine(pullRequest({ isDraft: true, failedChecks: 1 })), 'acme/website #482, draft, 1 CI job failed');
});

test('says what Yak does with the work', () => {
    const work = { repo: 'acme/website', branch: 'feat/saved-views', pullRequest: { number: 482, title: 'Add saved views' }, thread: null };
    assert.match(workNote(work, false), /answers reviews on #482/);
    assert.match(workNote({ ...work, pullRequest: null }, false), /opens a pull request/);
    assert.equal(workNote(work, true), 'Yak reads feat/saved-views and changes nothing.');
    assert.equal(startWorkLabel(work, false, false), 'Start on #482');
    assert.equal(startWorkLabel({ ...work, pullRequest: null }, true, false), 'Research this branch');
    assert.equal(startWorkLabel(work, false, true), 'Queue on #482');
});
