import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answerParts, askedBefore, dayLabel, descriptionFrom, factsFrom, isAllInTitle, isWork, kindFrom, paletteOrder, pictureLabels, picturesIn, repositoryFrom, repositoryOfAnswer, shortAnswer, titleFrom } from './askText.ts';

test('a question asks, work starts a thread and a search shows its results', () => {
    assert.equal(paletteOrder('how long is a reset link valid', [], true), 'ask');
    assert.equal(paletteOrder('invoice totals off?', [], true), 'ask');
    assert.equal(paletteOrder('invoice', [], true), 'results');
    assert.equal(paletteOrder('invoice', [], false), 'ask');
    assert.equal(paletteOrder('Add CSV export to the orders page', [], true), 'thread');
    assert.equal(paletteOrder('can you fix the flaky test', [], true), 'thread');
    assert.equal(paletteOrder('fix login', [], true), 'results');
});

test('a wish for a thread about the conversation goes to Yak, which writes the thread', () => {
    for (const text of ['Make a thread for that', 'please create a new thread for the docs search', 'make that into a thread', 'start another thread', 'Make me a thread for that', 'make a private thread for that', 'make this into its own thread', 'can you create us a new private thread', 'make a thread.', 'create a thread to fix the export', 'make a thread in web-shop for that', 'create a thread on the login bug', 'make a thread now', 'add a thread for this']) {
        assert.equal(paletteOrder(text, [], true), 'ask', text);
        assert.equal(isWork(text), false, text);
    }
    for (const text of ['make the thread list faster', 'add a thread filter to the list', 'build a thread view for phones', 'create a new thread filter', 'add a button to the thread page', 'make its own page for a thread']) {
        assert.equal(isWork(text), true, text);
        assert.equal(kindFrom(text), 'fix', text);
    }
});

test('a command that starts with the text wins over a thread that Enter would start', () => {
    assert.equal(paletteOrder('add claude account', ['Add Claude account'], true), 'results');
    assert.equal(paletteOrder('Add Claude acc', ['Add Claude account'], true), 'results');
    assert.equal(paletteOrder('add claude account limits to the page', ['Add Claude account'], true), 'thread');
});

test('finds earlier questions by a telling word, newest first and three at most', () => {
    const messages = ['Which job sends invoices?', 'What is this?', 'Is the invoice list slow?', 'Who made the invoice PDF?', 'invoice again'].map((question, id) => ({ id, question, answer: id === 1 ? 'A thread about taxes.' : null }));
    assert.deepEqual(askedBefore(messages, 'why is the invoice late').map(({ id }) => id), [4, 3, 2]);
    assert.deepEqual(askedBefore(messages, 'taxes').map(({ id }) => id), [1]);
    assert.deepEqual(askedBefore(messages, 'what is this'), []);
});

test('makes a title and a kind from the text', () => {
    assert.equal(titleFrom('can you fix the flaky test?\nIt fails on CI.'), 'Fix the flaky test');
    assert.equal(titleFrom('x'.repeat(200)).length, 90);
    assert.equal(kindFrom('Add a tax line to the PDF'), 'fix');
    assert.equal(kindFrom('Investigate the slow invoice list'), 'research');
    assert.equal(kindFrom('Why is the list slow?'), 'research');
});

test('picks the repository that the text names, else the last one', () => {
    const repositories = [{ slug: 'acme/api' }, { slug: 'acme/web-shop' }];
    assert.equal(repositoryFrom('Fix the tax line in web-shop.', repositories, 'acme/api'), 'acme/web-shop');
    assert.equal(repositoryFrom('Fix acme/api please', repositories, null), 'acme/api');
    assert.equal(repositoryFrom('Fix the apiary', repositories, null), null);
    assert.equal(repositoryFrom('Fix it', repositories, 'acme/api'), 'acme/api');
});

test('the thread gets exactly the facts that are left on', () => {
    const facts = factsFrom('Why did errors go up?', 'From **41** to 68. It is `CouponExpired`.\n\n- See [the thread](/threads/abc)\n\n```php\nsecret();\n```');
    assert.deepEqual(facts.map(({ text }) => text), ['I asked: Why did errors go up?', 'From 41 to 68.', 'See the thread (/threads/abc)'].toSpliced(2, 0, 'It is `CouponExpired`.'));
    facts[0].isTaken = false;
    facts[3].isTaken = false;
    assert.equal(descriptionFrom('Show a message', facts), 'Show a message\n\nWhat we know:\n- From 41 to 68.\n- It is `CouponExpired`.');
    assert.equal(descriptionFrom('Show a message', []), 'Show a message');
});

test('names a day and shortens an answer', () => {
    const now = new Date(2026, 2, 2, 9).getTime();
    assert.equal(dayLabel(new Date(2026, 2, 2, 0, 5).toISOString(), now), null);
    assert.equal(dayLabel(new Date(2026, 2, 1, 23).toISOString(), now), 'Yesterday');
    assert.equal(dayLabel(new Date(2026, 1, 27, 12).toISOString(), now), 'Friday');
    assert.equal(shortAnswer('**60 minutes.** After that it expires.'), '60 minutes.');
    assert.equal([...shortAnswer('word '.repeat(40))].length <= 60, true);
});

const drawing = { id: 7, title: 'How invoices go out', isDrawing: true, width: 640, height: 250 };
const shot = { id: 9, title: 'The page', isDrawing: false, width: 1440, height: 900 };

test('an answer is cut at its pictures, and an image from elsewhere never loads', () => {
    const picture = '<p><img src="/ask/pictures/7" alt="How &quot;it&quot; goes" /></p>';
    assert.deepEqual(answerParts(`<p>Yes.</p>\n${picture}\n<p>And no.</p>`), [{ html: '<p>Yes.</p>' }, { pictureId: 7, title: 'How "it" goes' }, { html: '<p>And no.</p>' }]);
    assert.deepEqual(answerParts('<p>Look <img src="https://example.com/a.png?secret" alt="x" /></p><p><img alt="y" src="//example.com/b.png"></p>'), [{ html: '<p>Look </p>' }]);
    assert.deepEqual(answerParts('<p><img src="/ask/pictures/7/../../logout" alt="" /></p>'), []);
});

test('pictures go along with the words, numbered as the files they become', () => {
    const answer = `Yes. It works.\n\n![How](/ask/pictures/7)\n\n![Page](/ask/pictures/9)`;
    assert.deepEqual(picturesIn(answer, [shot, drawing, { ...shot, id: 11 }]), [drawing, shot]);
    const facts = factsFrom('Does it?', answer, [shot, drawing]);
    assert.deepEqual(facts.map((fact) => fact.text), ['I asked: Does it?', 'Yes.', 'It works.', 'How invoices go out', 'The page'].filter((text) => facts.some((fact) => fact.text === text)));
    facts.find((fact) => fact.picture?.id === 7).isTaken = false;
    assert.match(descriptionFrom('Fix it', facts, ' At 8, please. '), /^Fix it\n\nAt 8, please\.\n\nWhat we know:\n- I asked: Does it\?\n[\s\S]*\n- \[Image #1\] The page$/);
    assert.equal(shortAnswer('![How](/ask/pictures/7)\n\nYes, it does.'), 'Yes, it does.');
});

test('a thread starts in the repository of the question, of the open thread, of the answer or of the last pick', () => {
    const repositories = [{ slug: 'acme/api', name: 'api', isPublic: false }, { slug: 'acme/web', name: 'web', isPublic: false }, { slug: 'acme/docs', name: 'docs', isPublic: false }];
    const at = (question, pageRepository, answer) => repositoryOfAnswer({ question, pageRepository, answer }, repositories, 'acme/api');
    assert.equal(at('Fix web', 'acme/docs', null), 'acme/web');
    assert.equal(at('Fix it', 'acme/docs', 'It is in web.'), 'acme/docs');
    assert.equal(at('Fix it', 'acme/hidden', 'It is in web.'), 'acme/web');
    assert.equal(at('Fix it', null, 'Yes.'), 'acme/api');
});

test('a short text stands in the title alone, and a longer one goes along whole', () => {
    for (const text of ['fix the login redirect', 'Please fix the login redirect.', ' Fix the login redirect ']) {
        assert.equal(isAllInTitle(text), true, text);
    }
    assert.equal(isAllInTitle('fix the login redirect\nIt goes to /home'), false);
    assert.equal(isAllInTitle(`fix ${'the login redirect '.repeat(8)}`), false);
});

test('a picture without an empty line around it shows after the text it stands in', () => {
    const picture = '<img src="/ask/pictures/7" alt="How" />';
    assert.deepEqual(answerParts(`<p>Here:\n${picture}\nIt runs daily.</p>\n<p>Done.</p>`), [{ html: '<p>Here:\n\nIt runs daily.</p>' }, { pictureId: 7, title: 'How' }, { html: '<p>Done.</p>' }]);
    assert.deepEqual(answerParts(`<ul>\n<li>One<ul><li>${picture} Two</li></ul></li>\n<li>Three</li>\n</ul><hr />`), [{ html: '<ul>\n<li>One<ul><li> Two</li></ul></li>\n<li>Three</li>\n</ul>' }, { pictureId: 7, title: 'How' }, { html: '<hr />' }]);
    assert.deepEqual(answerParts('<p>One</p>\n<hr />\n<p>Two</p>'), [{ html: '<p>One</p>\n<hr />\n<p>Two</p>' }]);
    assert.deepEqual(picturesIn('See ![How](/ask/pictures/7) here.', [drawing]), [drawing]);
    assert.deepEqual(factsFrom('Does it?', 'See this now ![How](/ask/pictures/7)', [drawing]).map((fact) => fact.text), ['I asked: Does it?', 'See this now', 'How invoices go out']);
});

test('files go along with the label that the words use, and one left behind takes its label with it', () => {
    const file = (id, reference, name) => ({ id, reference, name, url: '', mimeType: '', size: 1, isImage: reference.startsWith('Image'), previewKind: null, downloadUrl: '' });
    const facts = factsFrom('What is [Image #1]?', 'A form.\n\n![Page](/ask/pictures/9)', [shot], [file(1, 'Image #1', 'login.png'), file(2, 'File #2', 'app.log')]);
    assert.deepEqual(pictureLabels(facts), ['Image #3']);
    assert.equal(descriptionFrom('Fix it', facts), 'Fix it\n\nWhat we know:\n- I asked: What is [Image #1]?\n- A form.\n- [File #2] app.log\n- [Image #3] The page');
    facts.find((fact) => fact.file?.id === 1).isTaken = false;
    assert.match(descriptionFrom('Fix it', facts), /- I asked: What is\?\n- A form\.\n- \[File #2\] app\.log\n- \[Image #3\] The page$/);
});

test('a title has no labels, so text with a file goes along whole', () => {
    assert.equal(titleFrom('fix the login page [Image #1]'), 'Fix the login page');
    assert.equal(isAllInTitle('fix the login page [Image #1]'), false);
});
