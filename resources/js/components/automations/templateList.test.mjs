import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canDraw, charactersLeft, findTemplates, MAX_LENGTH, TEMPLATE_GROUPS, TEMPLATES } from './templateList.ts';

test('every template has a text that fits the box and no dash for a pause', () => {
    for (const template of TEMPLATES) {
        assert.ok(canDraw(template.text, false), template.key);
        assert.ok(!/[\u2013\u2014]/.test(`${template.label} ${template.hint} ${template.text} ${template.when}`), template.key);
        assert.ok(TEMPLATE_GROUPS.some((group) => group.key === template.group), template.key);
    }
    assert.equal(new Set(TEMPLATES.map((template) => template.key)).size, TEMPLATES.length);
    assert.ok(TEMPLATE_GROUPS.every((group) => findTemplates('', group.key).length > 0));
});

test('the library finds ideas by every word of the search, within a group', () => {
    assert.equal(findTemplates('').length, TEMPLATES.length);
    assert.deepEqual(findTemplates('readme').map((template) => template.key), ['readme-setup']);
    assert.deepEqual(findTemplates('README SETUP', 'user').map((template) => template.key), ['readme-setup']);
    assert.deepEqual(findTemplates('readme', 'health'), []);
    assert.ok(findTemplates('', 'yak').every((template) => template.group === 'yak'));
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
