import assert from 'node:assert/strict';
import { test } from 'node:test';
import { canDraw, charactersLeft, FEATURED, findTemplates, MAX_LENGTH, TEMPLATE_GROUPS, TEMPLATES } from './templates.ts';

test('every template has a text that fits the box and no dash for a pause', () => {
    assert.equal(TEMPLATES.length, 33);
    for (const template of TEMPLATES) {
        assert.ok(canDraw(template.text, false), template.key);
        assert.ok(!/[\u2013\u2014]/.test(`${template.label} ${template.hint} ${template.text} ${template.when}`), template.key);
        assert.ok(TEMPLATE_GROUPS.some((group) => group.key === template.group), template.key);
    }
    assert.equal(new Set(TEMPLATES.map((template) => template.key)).size, 33);
    assert.deepEqual(FEATURED.map((template) => template.label), ['CI run-time', 'Flaky tests', 'Security advisories', 'Weekly digest', 'Thread retro']);
});

test('the library finds ideas by every word of the search, within a group', () => {
    assert.equal(findTemplates('', null).length, 33);
    assert.deepEqual(findTemplates('readme', null).map((template) => template.key), ['readme-setup']);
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
