import assert from 'node:assert/strict';
import { test } from 'node:test';
import { WRITE_REQUEST, filesNamedIn, pageDetail, pageName, repositoryIn, requestState, requestsOf, rowFiles, suggestionsOf, writeAgain, unbuiltRequests } from './ideaScreen.ts';

const file = (name, extra = {}) => ({ name, createdAt: '2026-03-02T09:00:00Z', versions: [], page: { title: null, parts: null, isGone: false }, ...extra });

test('a page has a name in words, never its file name', () => {
    assert.equal(pageName(file('price-by_seat.html')), 'Price by seat');
    assert.equal(pageName(file('a.html', { page: { title: 'Palette and conversation', parts: null, isGone: false } })), 'Palette and conversation');
    assert.equal(pageName(file('build.md')), 'The request');
    assert.equal(pageName(file('where-are-we.html', { page: { title: 'Status', parts: null, isGone: false } })), 'Where we are');
});

test('the summary comes first and the rest keeps its order', () => {
    assert.deepEqual(rowFiles([file('a.html'), file('where-are-we.html'), file('b.html')]).map(({ name }) => name), ['where-are-we.html', 'a.html', 'b.html']);
});

test('the summary shows its counts only when Yak could read them', () => {
    const point = { text: 'x', url: null };
    assert.equal(pageDetail(file('where-are-we.html', { page: { title: null, isGone: false, parts: { decided: [point, point], open: [point], looked: [], tested: [] } } }), 4), '2 decided, 1 open');
    assert.equal(pageDetail(file('where-are-we.html'), 1), '1 version');
});

test('the list at the end of a reply becomes suggestions, and leaves the reply', () => {
    assert.deepEqual(suggestionsOf('<p>Done.</p>\n<p>Next:</p>\n<ul>\n<li>Make it <strong>calmer</strong></li>\n<li>Try &amp; test it</li>\n</ul>\n'), { suggestions: ['Make it calmer', 'Try & test it'], rest: '<p>Done.</p>\n' });
});

test('any other end of a reply stays as it is', () => {
    const four = `<p>Next:</p><ul>${'<li>One</li>'.repeat(4)}</ul>`;
    for (const html of ['<p>Done.</p>', '<p>Two things:</p><ul><li>a</li></ul>', '<p>Next:</p><ul><li>a</li></ul><p>Which one?</p>', '<p>Next:</p><ul><li>a<ul><li>b</li></ul></li></ul>', four]) {
        assert.deepEqual(suggestionsOf(html), { suggestions: [], rest: html });
    }
});

test('the first repository that the text names is picked, by its whole name', () => {
    const repositories = ['acme/app', 'acme/app-ios', 'acme/docs'].map((slug) => ({ slug, fullName: slug }));
    assert.equal(repositoryIn('Needs `acme/app-ios` first, then acme/app.', repositories), 'acme/app-ios');
    assert.equal(repositoryIn('See https://github.com/Acme/Docs.', repositories), 'acme/docs');
    assert.equal(repositoryIn('Needs acme/other and my-acme/app', repositories), undefined);
    assert.equal(repositoryIn('Needs acme/web.', [{ slug: 'acme-web', fullName: 'acme/web' }]), 'acme-web');
});

test('the text is being written until a file newer than the request arrives', () => {
    const asked = [{ text: WRITE_REQUEST, sentAt: '2026-03-02T10:00:00Z', state: 'read' }];
    const state = (extra) => requestState({ file: null, messages: asked, isWorking: true, unsent: [], ...extra }).state;
    assert.equal(state({ messages: [] }), 'none');
    assert.equal(state({}), 'writing');
    assert.equal(state({ file: file('build.md') }), 'writing');
    assert.equal(state({ file: file('build.md', { versions: [{ createdAt: '2026-03-02T10:05:00Z' }] }) }), 'ready');
    assert.equal(state({ isWorking: false }), 'nothing');
    assert.equal(state({ isWorking: false, unsent: [{ text: WRITE_REQUEST, status: 'refused' }] }), 'unsent');
});

test('each build has its own request, and the newest file of a name counts', () => {
    const names = (files) => requestsOf(files).map(({ name }) => name);
    assert.deepEqual(names([file('build-api.md'), file('builder.md'), file('build-site.md'), file('build-api.md')]), ['build-site.md', 'build-api.md']);
    assert.deepEqual(names([file('build.md', { page: { title: null, parts: null, isGone: true } })]), []);
    assert.equal(pageName(file('build-public-api.md')), 'The request: public api');
});

test('a request brings the files that it names, by their exact names', () => {
    const files = [file('mockup.html'), file('images.zip'), file('old-mockup.html'), file('build.md')];
    assert.deepEqual(filesNamedIn('Use `mockup.html` and images.zip. See build.md.', files).map(({ name }) => name), ['mockup.html', 'images.zip']);
});

test('writing one request again says nothing about another one', () => {
    const asked = [{ text: writeAgain({ name: 'build-api.md' }), sentAt: '2026-03-02T10:00:00Z', state: 'read' }];
    const state = (name) => requestState({ file: file(name), messages: asked, isWorking: true, unsent: [] }).state;
    assert.equal(state('build-api.md'), 'writing');
    assert.equal(state('build-site.md'), 'ready');
});

test('a text with a build is not offered again, unless that build closed without a merge', () => {
    const requests = ['build-api.md', 'build-site.md'].map((name) => ({ name }));
    const names = (builds) => unbuiltRequests(requests, builds).map(({ name }) => name);

    assert.deepEqual(names([{ request: null, isOver: false }]), ['build-api.md', 'build-site.md']);
    assert.deepEqual(names([{ request: 'build-api.md', isOver: false }]), ['build-site.md']);
    assert.deepEqual(names([{ request: 'build-api.md', isOver: true }]), ['build-api.md', 'build-site.md']);
    assert.deepEqual(names([{ request: 'build-api.md', isOver: true }, { request: 'build-api.md', isOver: false }]), ['build-site.md']);
});
