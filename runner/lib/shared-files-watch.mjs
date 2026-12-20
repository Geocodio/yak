import fs from 'node:fs';
import path from 'node:path';

export const SHARED_FILES_POLL_MS = 2_000;
const MAX_NAMES = 20;

// Modification time and size of each file directly inside the folder; empty while the folder does not exist.
export function readStamps(directory) {
  const stamps = new Map();
  let names = [];
  try { names = fs.readdirSync(directory); } catch { return stamps; }
  for (const name of names) {
    try {
      const stat = fs.lstatSync(path.join(directory, name));
      if (stat.isFile()) stamps.set(name, `${stat.mtimeMs} ${stat.size}`);
    } catch { /* removed while being read */ }
  }
  return stamps;
}

// Returns a function that names the files that are new or changed since it last named them. A file is named once two
// looks in a row find the same stamp, so a file still being written waits. Polling, not fs.watch: the folder may not
// exist yet, and Claude can delete and recreate it.
export function createSharedFilesWatch(directory, read = readStamps) {
  const reported = read(directory);
  let previous = reported;
  return () => {
    const current = read(directory);
    const changed = [...current].filter(([name, stamp]) => stamp !== reported.get(name) && stamp === previous.get(name)).slice(0, MAX_NAMES);
    previous = current;
    for (const [name, stamp] of changed) reported.set(name, stamp);
    return changed.map(([name]) => name);
  };
}
