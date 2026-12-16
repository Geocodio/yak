import assert from 'node:assert/strict';
import { test } from 'node:test';
import { iconTone } from './iconTone.ts';

test('the same slug always gets the same tone', () => {
    assert.equal(iconTone('new-thread-page'), iconTone('new-thread-page'));
});

test('different slugs spread over the tones', () => {
    const tones = new Set(['new-thread-page', 'link-to-message', 'question-cards', 'usage-page'].map(iconTone));

    assert.ok(tones.size >= 2);
    assert.ok([...tones].every((tone) => ['accent', 'info', 'merged', 'ok'].includes(tone)));
});
