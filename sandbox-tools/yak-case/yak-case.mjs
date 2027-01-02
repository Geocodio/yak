#!/usr/bin/env node
// Runs one case of a pull request review inside a sandbox. Yak pushes this file and calls `yak-case run` with JSON on
// stdin; Claude calls `yak-case try plan.json` to check the plan it wrote. Node's own modules only: a sandbox has no others.
import { spawnSync } from 'node:child_process';
import { existsSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const MARKER = '@@yak-case-result@@';
const OUTPUT_LIMIT = 24_000;
const SESSION = 'yak-case';
const CONFIG = '/tmp/yak-case.json';
/** The restore command of the last `try`, whose cases left their data in the app. */
const TRIED = '/tmp/yak-case-tried.json';

/** Puts the values that the setup printed in the place of `{{name}}`. */
export function fill(value, names) {
    if (typeof value === 'string') {
        return value.replace(/\{\{\s*([\w.-]+)\s*\}\}/g, (whole, name) => names[name] ?? whole);
    }

    if (Array.isArray(value)) {
        return value.map((item) => fill(item, names));
    }

    return value !== null && typeof value === 'object' ? Object.fromEntries(Object.entries(value).map(([key, item]) => [key, fill(item, names)])) : value;
}

/** The `YAK_SET name=value` lines of a setup: ids of new records, a code for the second factor. */
export function namesIn(output) {
    return Object.fromEntries([...output.matchAll(/^YAK_SET ([\w.-]+)=(.*)$/gm)].map(([, name, value]) => [name, value.trim()]));
}

/**
 * What a cut never splits: a bearer token with its label, an address with its password, or a word up to a quote or bracket. A
 * password can hold quotes, but no more than 200 characters go: in compact JSON an address and an @ can be far apart.
 */
const WHOLE = /[^\s"'`<>{}[\]]*Bearer\s+[^\s"'`<>{}[\]]+|[^\s"'`<>{}[\]]*:\/\/[^\s/@]{1,200}@[^\s"'`<>{}[\]]*|[^\s"'`<>{}[\]]+/g;

/**
 * Cuts a long text to one end and drops what lies across the cut. Yak hides secrets after this, and it recognizes one only
 * when it is complete and its label is there.
 */
export function cut(text, limit, end = 'start') {
    if (text.length <= limit) {
        return text;
    }

    const at = end === 'start' ? limit : text.length - limit;

    for (const { 0: whole, index } of text.matchAll(WHOLE)) {
        if (index >= at) {
            break;
        }

        if (index + whole.length > at) {
            return end === 'start' ? text.slice(0, index) : text.slice(index + whole.length);
        }
    }

    return end === 'start' ? text.slice(0, at) : text.slice(at);
}

class CaseFailed extends Error {}

export function createRunner({ url, workspace, save, restore, script, timeoutSeconds = 110, browser = ['agent-browser'] }) {
    const deadline = Date.now() + timeoutSeconds * 1000;
    const ran = [];
    const left = () => Math.max(1000, deadline - Date.now());

    function shell(command, { isShown = true, mayFail = false } = {}) {
        const result = spawnSync('bash', ['-lc', command], { cwd: workspace, encoding: 'utf8', timeout: left(), maxBuffer: 32 * 1024 * 1024 });
        const output = `${result.stdout ?? ''}${result.stderr ?? ''}`.trim();
        const isOk = result.status === 0;

        if (isShown) {
            ran.push({ command, output: cut(output.replace(/^YAK_SET .*$/gm, '').trim(), OUTPUT_LIMIT, 'end'), ok: isOk });
        }

        if (!isOk && !mayFail) {
            throw new CaseFailed(`A command failed (exit code ${result.status ?? 'none, it took too long'}): ${cut(output, 600, 'end') || cut(command, 200)}`);
        }

        return { output: cut(output, OUTPUT_LIMIT, 'end'), exitCode: result.status ?? 124 };
    }

    function browse(...words) {
        const result = spawnSync(browser[0], [...browser.slice(1), '--session', SESSION, ...words], { encoding: 'utf8', timeout: Math.min(left(), 40_000) });

        if (result.status !== 0) {
            throw new CaseFailed(cut((result.stderr || result.stdout || 'The browser did not answer.').trim(), 500));
        }

        return result.stdout.trim();
    }

    function inPage(expression) {
        const answer = browse('eval', `(async function () { ${script}\ntry { return { value: await (${expression}) }; } catch (error) { return { error: String(error.message) }; } }())`);
        const { value, error } = JSON.parse(answer);

        if (error !== undefined) {
            throw new CaseFailed(error);
        }

        return value;
    }

    function open(path) {
        browse('open', new URL(path, url).href);
        const status = inPage("Promise.resolve((performance.getEntriesByType('navigation')[0] || {}).responseStatus || 200)");

        if (status >= 400) {
            throw new CaseFailed(`${path} answered with status ${status}.`);
        }
    }

    function walk(steps) {
        for (const step of steps) {
            if (step.do === 'open') {
                open(step.value);
            } else {
                inPage(`caseSteps.run(${JSON.stringify(step)})`);
            }
        }
    }

    function session() {
        const directory = mkdtempSync(join(tmpdir(), 'yak-case-'));

        try {
            const file = join(directory, 'state.json');
            browse('state', 'save', file);
            const { cookies = [], origins = [] } = JSON.parse(readFileSync(file, 'utf8'));

            return {
                cookies: cookies.map(({ name, value, path, httpOnly }) => ({ name, value, path, httpOnly })),
                storage: Object.fromEntries((origins[0]?.localStorage ?? []).map(({ name, value }) => [name, value])),
            };
        } finally {
            rmSync(directory, { recursive: true, force: true });
        }
    }

    async function request({ method, path, headers, body }) {
        const response = await fetch(new URL(path, url), { method, headers, body: method === 'GET' ? undefined : (body ?? undefined), redirect: 'manual', signal: AbortSignal.timeout(left()) });
        const text = await response.text();
        let shown = text;

        try {
            shown = JSON.stringify(JSON.parse(text), null, 2);
        } catch {
            // Not JSON: the text stays as the app sent it.
        }

        return { output: cut(`${response.status} ${response.statusText}\n${shown}`.trim(), OUTPUT_LIMIT), exitCode: response.status >= 500 ? 1 : 0 };
    }

    function test(command, runs) {
        let last = { output: '', exitCode: 0 };
        let passed = 0;

        for (let run = 0; run < runs; run++) {
            last = shell(command, { isShown: run === 0, mayFail: true });
            passed += last.exitCode === 0 ? 1 : 0;
        }

        return { output: `${last.output}\n\nPassed ${passed} of ${runs} ${runs === 1 ? 'run' : 'runs'}`.trim(), exitCode: passed === runs ? 0 : 1 };
    }

    /** `prove` does the whole case and checks it. `prepare` stops where the reviewer takes over: signed in, at the page. */
    async function run(definition, { isProof, isBase = false }) {
        shell(restore, { isShown: false });
        const names = definition.setup ? namesIn(shell(definition.setup).output) : {};
        const filled = fill({ page: definition.page, sign_in: definition.sign_in, steps: definition.steps, expect: definition.expect, command: definition.command, request: definition.request }, names);
        const result = { ok: true, error: null, page: filled.page, steps: filled.steps, expect: filled.expect, session: {}, output: null, exitCode: null };

        if (definition.kind === 'page') {
            try {
                browse('cookies', 'clear');
            } catch {
                // The first case has no browser yet.
            }

            if (filled.sign_in.length > 0) {
                walk(filled.sign_in);
                // The browser saves the cookies of the page it is on, so the answer to the sign in must be in.
                browse('wait', '1000');
                result.session = session();
            }

            if (isProof) {
                open(filled.page);
                walk(filled.steps);
                const missing = inPage(`caseSteps.expectTexts(${JSON.stringify(filled.expect)})`);

                if (missing !== null) {
                    throw new CaseFailed(`The page does not show "${missing}".`);
                }
            }
        } else {
            Object.assign(result, definition.kind === 'request' ? await request(filled.request) : definition.kind === 'test' ? test(filled.command, definition.runs) : shell(filled.command, { mayFail: true }));

            if (isProof && !isBase) {
                const missing = filled.expect.find((text) => !result.output.toLowerCase().includes(text.toLowerCase()));

                if (missing !== undefined) {
                    throw new CaseFailed(`The output does not hold "${missing}".`);
                }
            }
        }

        return result;
    }

    return {
        ran,
        save: () => shell(save, { isShown: false }),
        // It may fail: a plan with a wrong restore command must be possible to correct.
        undo: (command) => shell(command, { isShown: false, mayFail: true }),
        run,
        close: () => spawnSync(browser[0], [...browser.slice(1), '--session', SESSION, 'close'], { timeout: 10_000 }),
    };
}

async function answer(input) {
    const runner = createRunner(input);

    try {
        if (input.action === 'save') {
            // Otherwise the data of a tried case becomes the start of every case, and its setup finds its own rows.
            if (existsSync(TRIED)) {
                runner.undo(JSON.parse(readFileSync(TRIED, 'utf8')));
            }

            runner.save();

            return { ok: true, ran: [] };
        }

        return { ...(await runner.run(input.case, { isProof: input.action === 'prove', isBase: input.isBase })), ran: runner.ran };
    } catch (error) {
        return { ok: false, error: error instanceof CaseFailed ? error.message : `The case broke: ${error.message}`, ran: runner.ran };
    } finally {
        runner.close();
    }
}

/** What Claude runs while it writes the plan: every case twice, as Yak does later. */
async function tryPlan(path) {
    const plan = JSON.parse(readFileSync(path, 'utf8'));
    const config = existsSync(CONFIG) ? JSON.parse(readFileSync(CONFIG, 'utf8')) : {};
    const input = { ...config, save: plan.save ?? '', restore: plan.restore ?? '' };
    let isAllRight = true;
    const saved = await answer({ ...input, action: 'save' });

    if (!saved.ok) {
        console.log(`The save command failed: ${saved.error}`);
        process.exit(1);
    }

    // Before the first case, so a try that is stopped halfway is undone too.
    writeFileSync(TRIED, JSON.stringify(input.restore));

    for (const row of plan.cases ?? []) {
        const definition = { setup: '', sign_in: [], steps: [], expect: [], runs: 1, ...row };

        for (const time of ['first', 'second']) {
            const result = await answer({ ...input, action: 'prove', case: definition });
            isAllRight &&= result.ok;
            console.log(`${result.ok ? 'right' : 'WRONG'}  ${definition.name} (${time} run)${result.error ? `: ${result.error}` : ''}`);

            if (result.output) {
                console.log(result.output.slice(0, 2000));
            }
        }
    }

    process.exit(isAllRight ? 0 : 1);
}

if (process.argv[1] && fileURLToPath(import.meta.url) === process.argv[1]) {
    if (process.argv[2] === 'try') {
        await tryPlan(process.argv[3]);
    } else if (process.argv[2] === 'config') {
        writeFileSync(CONFIG, readFileSync(0, 'utf8'));
    } else {
        console.log(MARKER + JSON.stringify(await answer(JSON.parse(readFileSync(0, 'utf8')))));
    }
}
