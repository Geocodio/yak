import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canDraw, charactersLeft, MAX_LENGTH, TEMPLATES } from './templates.ts';

test('every template has a text that fits the box and no dash for a pause', () => {
    assert.equal(TEMPLATES.length, 5);
    for (const template of TEMPLATES) {
        assert.ok(canDraw(template.text, false), template.key);
        assert.ok(!/[\u2013\u2014]/.test(`${template.label} ${template.hint} ${template.text}`), template.key);
    }
    assert.equal(new Set(TEMPLATES.map((template) => template.key)).size, 5);
});

test('the box sends only a sentence, once', () => {
    assert.equal(canDraw('  a ', false), false);
    assert.equal(canDraw('CI is slow', true), false);
    assert.equal(canDraw('x'.repeat(MAX_LENGTH + 1), false), false);
    assert.equal(canDraw('CI is slow', false), true);
});

test('the count of what is left shows only near the end', () => {
    assert.equal(charactersLeft('short'), null);
    assert.equal(charactersLeft('x'.repeat(MAX_LENGTH - 150)), 150);
});
