import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readOutputStyle } from './writingStyle.ts';

test('an output style file gives its name and its instructions without the front matter', () => {
    const file = '---\r\nname: "Simple Technical"\r\ndescription: Plain words\r\nkeep-coding-instructions: true\r\n---\r\n\r\n# Simple Technical\r\n\r\nUse plain words.\r\n';
    assert.deepEqual(readOutputStyle(file), { name: 'Simple Technical', text: '# Simple Technical\n\nUse plain words.' });
});

test('a file without front matter, or without a name in it, keeps all of its text', () => {
    assert.deepEqual(readOutputStyle('Use plain words.\n'), { name: null, text: 'Use plain words.' });
    assert.deepEqual(readOutputStyle('---\ndescription: x\n---\nBe brief.'), { name: null, text: 'Be brief.' });
});
