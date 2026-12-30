import assert from 'node:assert/strict';
import { test } from 'node:test';
import { answerLineWords } from './answerLineWords.ts';

const form = (...texts) => texts.map((question, index) => ({ id: `q${index}`, header: 'Q', question, options: [], multiSelect: false, context: [] }));
const open = (extra = {}) => ({ id: 'o1', threadId: 'thread01', from: null, forName: null, canAnswer: true, questions: [{ text: 'Open a pull request?', options: [] }], ...extra });
const repository = (canAnswer) => ({ prompt: 'Which repository?', options: [], selected: null, canAnswer });
const words = (given) => answerLineWords({ questions: [], status: { answered: 0, hasFailed: false }, repositoryQuestion: null, openQuestions: [], ...given });

test('says nothing without a question', () => {
    assert.equal(words({}), null);
});

test('the form names its one question, or how many of several are answered', () => {
    assert.deepEqual(words({ questions: form('Which width?') }), { title: 'Yak needs your answer', detail: 'Which width?', action: 'Answer', hasFailed: false });
    assert.equal(words({ questions: form('One?', 'Two?'), status: { answered: 1, hasFailed: false } }).detail, '1 of 2 answered');
});

test('the form says that its answers were not sent', () => {
    const { title, hasFailed } = words({ questions: form('Which width?'), status: { answered: 1, hasFailed: true } });

    assert.deepEqual([title, hasFailed], ['Your answers were not sent', true]);
});

test('offers Answer only to a person who can answer, and Show to everybody else', () => {
    assert.equal(words({ repositoryQuestion: repository(true) }).action, 'Answer');
    assert.equal(words({ repositoryQuestion: repository(false) }).action, 'Show');
    assert.equal(words({ openQuestions: [open()] }).action, 'Answer');
    assert.equal(words({ openQuestions: [open({ canAnswer: false })] }).action, 'Show');
});

test('names the sub-thread that asks', () => {
    assert.equal(words({ openQuestions: [open()] }).title, 'Yak asks');
    assert.equal(words({ openQuestions: [open({ from: 'website' })] }).title, 'Website asks');
});

test('what Yak waits on comes before an open question', () => {
    assert.equal(words({ questions: form('Which width?'), repositoryQuestion: repository(true), openQuestions: [open()] }).detail, 'Which width?');
    assert.equal(words({ repositoryQuestion: repository(true), openQuestions: [open()] }).detail, 'Which repository?');
});

test('a proposed automation comes last, and says when it was not turned on', () => {
    const automation = { name: 'Weekly report', hasFailed: false };

    assert.deepEqual(words({ automation }), { title: 'Automation ready to check', detail: 'Weekly report', action: 'Show', hasFailed: false });
    assert.equal(words({ automation: { ...automation, hasFailed: true } }).title, 'The automation was not turned on');
    assert.equal(words({ automation, openQuestions: [open()] }).title, 'Yak asks');
});
