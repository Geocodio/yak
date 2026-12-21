import assert from 'node:assert/strict';
import { test } from 'node:test';
import { intentCaption } from './intentCaption.ts';

test('a public repo names the public pull request in the walkthrough lines, and the preview lines stay', () => {
    assert.equal(intentCaption('record_walkthrough', true), 'Sent from the Open public pull request menu: record a walkthrough');
    assert.equal(intentCaption('record_walkthrough_and_open_pr', true), 'Sent from the Open public pull request menu: record a walkthrough and open the public pull request');
    assert.equal(intentCaption('fix_preview', true), intentCaption('fix_preview', false));
});

test('another repo keeps the lines', () => {
    assert.equal(intentCaption('record_walkthrough_and_open_pr', false), 'Sent from the Open PR menu: record a walkthrough and open the PR');
});

test('a held step answer and an allowed list change carry a marker instead of a caption', () => {
    assert.equal(intentCaption('held_step', false), null);
    assert.equal(intentCaption('allowed_list', true), null);
});
