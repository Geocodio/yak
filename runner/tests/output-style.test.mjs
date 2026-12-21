import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, mkdtempSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { OUTPUT_STYLE_FILE, writeOutputStyle } from '../lib/output-style.mjs';

test('it writes a style of the person\'s own into output-styles of the config folder, and removes it again without one', () => {
  const claudeConfigDir = mkdtempSync(join(tmpdir(), 'config-'));
  const path = join(claudeConfigDir, 'output-styles', OUTPUT_STYLE_FILE);

  writeOutputStyle({ claudeConfigDir, outputStyle: { name: 'Plain', file: '---\nname: Plain\n---\n\nWrite plainly.\n' } });
  assert.equal(readFileSync(path, 'utf8'), '---\nname: Plain\n---\n\nWrite plainly.\n');

  writeOutputStyle({ claudeConfigDir, outputStyle: { name: 'Concise', file: null } });
  assert.equal(existsSync(path), false);

  writeOutputStyle({ claudeConfigDir, outputStyle: null });
  assert.equal(existsSync(path), false);
});

test('it writes nothing without a config folder', () => {
  assert.doesNotThrow(() => writeOutputStyle({ outputStyle: { name: 'Plain', file: 'x' } }));
});
