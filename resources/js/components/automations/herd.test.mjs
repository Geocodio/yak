import assert from 'node:assert/strict';
import { test } from 'node:test';
import { yakFor } from './herd.ts';
import { TEMPLATES } from './templateList.ts';

test('an automation made from an idea gets the yak that offered the idea', () => {
    for (const { label, text, group } of TEMPLATES) {
        assert.equal(yakFor({ name: label, prompt: text, builtIn: null }), group, label);
    }
});

test('the name decides, the prompt helps when the name says nothing, and the plain yak takes the rest', () => {
    assert.equal(yakFor({ name: 'Trim CI run-time', prompt: 'Read the docs first.', builtIn: null }), 'health');
    assert.equal(yakFor({ name: 'Every morning', prompt: 'Follow one guide and fix what fails.', builtIn: null }), 'user');
    assert.equal(yakFor({ name: 'Every morning', builtIn: null }), 'plain');
});

test('a built-in job has a fixed yak, and one we do not know yet has the plain yak', () => {
    assert.equal(yakFor({ name: 'Tune PR reviews', builtIn: 'tune-pr-reviews' }), 'yak');
    assert.equal(yakFor({ name: 'Fix new Sentry issues', builtIn: 'sentry' }), 'reliability');
    assert.equal(yakFor({ name: 'Fix CI failures', builtIn: 'something-new' }), 'plain');
});
