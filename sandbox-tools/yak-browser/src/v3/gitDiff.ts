import { execFileSync } from 'node:child_process';

const git = (cwd: string, args: string[]): string => execFileSync('git', args, { cwd, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024, stdio: ['ignore', 'pipe', 'ignore'] });

const refExists = (cwd: string, ref: string): boolean => {
  try {
    git(cwd, ['rev-parse', '--verify', '--quiet', `${ref}^{commit}`]);
    return true;
  } catch {
    return false;
  }
};

/** The default branch name: origin/HEAD, else main, else master (local or on origin). Falls back to `main`. */
export function defaultBranch(projectRoot: string): string {
  try {
    const name = git(projectRoot, ['symbolic-ref', '--short', 'refs/remotes/origin/HEAD']).trim().replace(/^origin\//, '');
    if (name) return name;
  } catch {
    // no origin/HEAD
  }
  return ['main', 'master'].find((n) => refExists(projectRoot, n) || refExists(projectRoot, `origin/${n}`)) ?? 'main';
}

/** New-side line ranges (inclusive) per file from `git diff -U0 <base>...HEAD`. Pure deletions add no range. */
export function diffHunks(projectRoot: string, base: string): Map<string, [number, number][]> {
  const ref = [`origin/${base}`, base].find((r) => refExists(projectRoot, r));
  if (!ref) throw new Error(`cannot diff against ${base}`);
  const out = git(projectRoot, ['diff', '-U0', '--no-color', '--no-ext-diff', `${ref}...HEAD`]);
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
