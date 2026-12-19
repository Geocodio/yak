import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';

export const OUTPUT_STYLE_FILE = 'yak-writing-style.md';

// Claude Code finds a style of the person's own only as a file. The config folder's output-styles/ is the user level,
// and the file goes again when the thread's style is a built-in one or none, so a stale copy never lingers.
export function writeOutputStyle(start) {
  if (!start.claudeConfigDir) return;
  const path = join(start.claudeConfigDir, 'output-styles', OUTPUT_STYLE_FILE);
  if (typeof start.outputStyle?.file === 'string') {
    mkdirSync(dirname(path), { recursive: true });
    writeFileSync(path, start.outputStyle.file);
  } else {
    rmSync(path, { force: true });
  }
}
