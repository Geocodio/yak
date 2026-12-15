import { execFileSync } from 'node:child_process';

const git = (cwd: string, args: string[]): string => execFileSync('git', args, { cwd, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'ignore'] });

/** The remote's default branch name, `main` when origin/HEAD is not set. */
export function defaultBranch(projectRoot: string): string {
  try {
    return git(projectRoot, ['symbolic-ref', '--short', 'refs/remotes/origin/HEAD']).trim().replace(/^origin\//, '') || 'main';
  } catch {
    return 'main';
  }
}

/** New-side line ranges (inclusive) per file from `git diff -U0 <base>...HEAD`. Pure deletions add no range. */
export function diffHunks(projectRoot: string, base: string): Map<string, [number, number][]> {
  const out = git(projectRoot, ['diff', '-U0', '--no-color', '--no-ext-diff', `${base}...HEAD`]);
  const files = new Map<string, [number, number][]>();
  let current: [number, number][] | null = null;
  for (const line of out.split('\n')) {
    if (line.startsWith('+++ ')) {
      current = line.startsWith('+++ b/') ? [] : null;
      if (current) files.set(line.slice(6), current);
      continue;
    }
    const m = current && line.match(/^@@ -\S+ \+(\d+)(?:,(\d+))? @@/);
    if (m) {
      const start = Number(m[1]);
      const count = m[2] === undefined ? 1 : Number(m[2]);
      if (count > 0) current!.push([start, start + count - 1]);
    }
  }
  return files;
}
