import assert from 'node:assert/strict';
import { test } from 'node:test';
import { decisionTextOf } from './decisionText.ts';

const message = { text: ' The total stays in sight. ', author: { id: 1 }, isRetry: false, intent: null };
const question = (changes = {}) => ({ header: '', question: 'Ask for the code again?', options: [{ label: 'Always (Recommended)', chosen: true }, { label: 'Never', chosen: false }], other: null, skipped: false, ...changes });
const answered = (changes = {}, questions = [question()]) => ({ ...message, text: 'Always', answeredQuestions: { questions, note: null, leftToClaude: false, cancelled: false, ...changes } });

test('a message of the viewer is a decision as it stands', () => {
    assert.equal(decisionTextOf(message, 1), 'The total stays in sight.');
});

test('an answer brings its question along, and a skipped one stays out', () => {
    assert.equal(decisionTextOf(answered({}, [question(), question({ question: 'Which color?', skipped: true }), question({ question: 'Where?', options: [], other: 'On top' })]), 1), 'Ask for the code again? Always\nWhere? On top');
});

test('nobody keeps the words of somebody else, or an answer that was none', () => {
    for (const [what, viewerId] of [[message, 2], [message, null], [{ ...message, author: null }, 1], [{ ...message, text: ' ' }, 1], [{ ...message, intent: 'fix_preview' }, 1], [answered({ cancelled: true }), 1], [answered({ leftToClaude: true }), 1]]) {
        assert.equal(decisionTextOf(what, viewerId), null);
    }
});
