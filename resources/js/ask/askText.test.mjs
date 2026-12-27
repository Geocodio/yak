import assert from 'node:assert/strict';
import { test } from 'node:test';
import { askedBefore, dayLabel, descriptionFrom, factsFrom, kindFrom, paletteOrder, repositoryFrom, shortAnswer, titleFrom } from './askText.ts';

test('a question asks, work starts a thread and a search shows its results', () => {
    assert.equal(paletteOrder('how long is a reset link valid', [], true), 'ask');
    assert.equal(paletteOrder('invoice totals off?', [], true), 'ask');
    assert.equal(paletteOrder('invoice', [], true), 'results');
    assert.equal(paletteOrder('invoice', [], false), 'ask');
    assert.equal(paletteOrder('Add CSV export to the orders page', [], true), 'thread');
    assert.equal(paletteOrder('can you fix the flaky test', [], true), 'thread');
    assert.equal(paletteOrder('fix login', [], true), 'results');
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
