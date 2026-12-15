import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';

export const RUN_TIMEOUT_MS = 20_000;

const SECRET_NAME = /TOKEN|SECRET|KEY|PASSWORD|PASSWD|CREDENTIAL|AUTH|PRIVATE|COOKIE|SESSION/i;

/** Replaces the value of every secret-looking parent environment variable (6+ characters) with [redacted]. */
export function scrubSecrets(text: string, env: NodeJS.ProcessEnv = process.env): string {
  let out = text;
  for (const [name, value] of Object.entries(env)) {
    if (value && value.length >= 6 && SECRET_NAME.test(name)) out = out.split(value).join('[redacted]');
  }
  return out;
}

export type RunResult = { output: string; exitCode: number; timedOut: boolean };

/** Runs a command with `bash -lc`, stdout and stderr merged. On timeout the whole process group is killed. */
export function runCommand(command: string, opts: { cwd: string; env: NodeJS.ProcessEnv; timeoutMs: number }): Promise<RunResult> {
  return new Promise((resolve) => {
    const child = spawn('bash', ['-lc', `exec 2>&1; ${command}`], { cwd: opts.cwd, env: opts.env, detached: true, stdio: ['ignore', 'pipe', 'ignore'] });
    let output = '';
    let timedOut = false;
    child.stdout!.on('data', (d: Buffer) => { output += d.toString('utf8'); });
    const timer = setTimeout(() => {
      timedOut = true;
      try { process.kill(-child.pid!, 'SIGKILL'); } catch { /* already gone */ }
    }, opts.timeoutMs);
    child.on('close', (code) => {
      clearTimeout(timer);
      resolve({ output, exitCode: code ?? 1, timedOut });
    });
    child.on('error', (err) => {
      clearTimeout(timer);
      resolve({ output: String(err), exitCode: 1, timedOut: false });
    });
  });
}

type SavedRun = { command: string; output: string; exitCode: number };

const file = (artifactsDir: string, shotId: string) => join(artifactsDir, 'terminal', `${shotId}.json`);

function readRuns(artifactsDir: string, shotId: string): SavedRun[] {
  const path = file(artifactsDir, shotId);
  if (!existsSync(path)) return [];
  try {
    return (JSON.parse(readFileSync(path, 'utf8')) as { runs: SavedRun[] }).runs ?? [];
  } catch {
    return [];
  }
}

/** The saved run at this index, or null when none exists or it was saved for another command. */
export function savedRun(artifactsDir: string, shotId: string, index: number, command?: string): SavedRun | null {
  const run = readRuns(artifactsDir, shotId)[index] ?? null;
  return run && (command === undefined || run.command === command) ? run : null;
}

export function saveRun(artifactsDir: string, shotId: string, index: number, run: SavedRun): void {
  const runs = readRuns(artifactsDir, shotId);
  runs[index] = run;
  mkdirSync(join(artifactsDir, 'terminal'), { recursive: true });
  writeFileSync(file(artifactsDir, shotId), JSON.stringify({ runs }, null, 2));
}

/** Replays the saved run unless rerun is set; otherwise executes, saves, and throws on timeout. */
export async function runOrReplay(
  ctx: { artifactsDir: string; shotId: string; projectRoot: string; rerun: boolean; timeoutMs?: number },
  index: number,
  command: string,
): Promise<SavedRun> {
  const saved = ctx.rerun ? null : savedRun(ctx.artifactsDir, ctx.shotId, index, command);
  if (saved) return { ...saved, output: scrubSecrets(saved.output) };
  const timeoutMs = ctx.timeoutMs ?? RUN_TIMEOUT_MS;
  const result = await runCommand(command, { cwd: ctx.projectRoot, env: process.env, timeoutMs });
  if (result.timedOut) throw new Error(`run timed out after ${timeoutMs / 1000} s: ${command}`);
  const run = { command, output: scrubSecrets(result.output), exitCode: result.exitCode };
  saveRun(ctx.artifactsDir, ctx.shotId, index, run);
  return run;
}
