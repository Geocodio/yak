import fs from 'node:fs';

const GIGABYTE = 1024 ** 3;
export const DEFAULT_WARN_RATIO = 0.85;
export const REARM_RATIO = 0.70;

// cgroup v2 files, readable from inside the container. A limit of "max" (or an unreadable file) means nothing to watch.
export function readCgroupMemory(root = '/sys/fs/cgroup') {
  let usedBytes = Number(fs.readFileSync(`${root}/memory.current`, 'utf8').trim());
  // Working set: reclaimable page cache (inactive_file) is not pressure, as in docker stats and Kubernetes.
  try {
    const inactiveFile = /^inactive_file (\d+)$/m.exec(fs.readFileSync(`${root}/memory.stat`, 'utf8'))?.[1];
    if (inactiveFile !== undefined) usedBytes = Math.max(0, usedBytes - Number(inactiveFile));
  } catch { /* without memory.stat the raw usage is the best estimate */ }
  const rawLimit = fs.readFileSync(`${root}/memory.max`, 'utf8').trim();
  const limitBytes = rawLimit === 'max' ? null : Number(rawLimit);
  return { usedBytes, limitBytes: Number.isFinite(limitBytes) ? limitBytes : null };
}

// Resident memory per process from /proc, including processes of other users. Unreadable pids are skipped.
export function listMemoryUsers(procRoot = '/proc') {
  let names = [];
  try { names = fs.readdirSync(procRoot).filter((name) => /^\d+$/.test(name)); } catch { return []; }
  const users = [];
  for (const name of names) {
    try {
      const command = fs.readFileSync(`${procRoot}/${name}/comm`, 'utf8').trim();
      const kilobytes = /^VmRSS:\s+(\d+) kB/m.exec(fs.readFileSync(`${procRoot}/${name}/status`, 'utf8'))?.[1];
      if (command && kilobytes !== undefined) users.push({ command, rssBytes: Number(kilobytes) * 1024 });
    } catch { /* kernel thread or the process exited while being read */ }
  }
  return users;
}

// Groups by command name and keeps the largest `limit` groups by summed RSS.
export function topMemoryUsers(users, limit = 5) {
  const groups = new Map();
  for (const { command, rssBytes } of users) {
    const group = groups.get(command) ?? { command, count: 0, rssBytes: 0 };
    group.count += 1;
    group.rssBytes += rssBytes;
    groups.set(command, group);
  }
  return [...groups.values()].sort((a, b) => b.rssBytes - a.rssBytes).slice(0, limit);
}

const gigabytes = (bytes) => `${(bytes / GIGABYTE).toFixed(1)} GB`;

export function formatMemoryWarning(usedBytes, limitBytes, top) {
  const largest = top.map((group) => `${group.command} ×${group.count} (${gigabytes(group.rssBytes)})`).join(', ');
  return `Yak: the sandbox is using ${gigabytes(usedBytes)} of its ${gigabytes(limitBytes)} memory limit. Largest: ${largest}. `
    + 'If memory runs out, the system stops you mid-task. Stop processes you started that you no longer need (leftover test runs, dev servers, browsers) before you continue.';
}
