import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { createServer } from 'node:http';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { after, test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { createRunner, cut, fill, namesIn } from './yak-case.mjs';

const workspace = mkdtempSync(join(tmpdir(), 'yak-case-test-'));
after(() => rmSync(workspace, { recursive: true, force: true }));

const runner = (more = {}) => createRunner({ url: 'http://localhost:1', workspace, save: 'cp data saved', restore: 'cp saved data', script: '', ...more });
const definition = { kind: 'command', setup: '', page: null, sign_in: [], steps: [], expect: [], command: 'cat data', request: null, runs: 1 };

test('values of the setup go in every text of a case, and an unknown name stays', () => {
    const names = namesIn('noise\nYAK_SET id=12\nYAK_SET email= a@b.c \nnot YAK_SET x=1');

    assert.deepEqual(names, { id: '12', email: 'a@b.c' });
    assert.deepEqual(fill({ page: '/orders/{{id}}', steps: [{ value: '{{ email }}' }], runs: 2, none: null, other: '{{nope}}' }, names), { page: '/orders/12', steps: [{ value: 'a@b.c' }], runs: 2, none: null, other: '{{nope}}' });
});

test('a text that is cut never ends or starts with half a word', () => {
    assert.equal(cut('login secret-1234 done', 12), 'login ');
    assert.equal(cut('login secret-1234 done', 10, 'end'), ' done');
    assert.equal(cut('short', 10), 'short');
});

test('a long text without spaces keeps what is around the word at the cut', () => {
    assert.equal(cut('{"id":1,"token":"secret-1234"}', 24), '{"id":1,"token":"');
    assert.equal(cut('{"token":"secret-1234","id":1}', 14, 'end'), '","id":1}');
});

test('a cut leaves nothing of a long token or of a password in an address', () => {
    const token = 'k'.repeat(1_500);

    assert.equal(cut(`{"auth":"Bearer ${token}"}`, 1_200), '{"auth":"');
    assert.equal(cut(`{"auth":"Bearer ${token}","id":1}`, 1_200, 'end'), '","id":1}');
    assert.equal(cut('go https://sam:pa"ss{word@example.com/x', 24), 'go ');
    assert.equal(cut('https://sam:pa"ss{word@example.com/x done', 28, 'end'), ' done');
});

test('compact JSON with a web address and an @ far behind it keeps nearly everything', () => {
    const json = `{"site":"https://example.com","rows":[${'{"id":1},'.repeat(3_000)}{"id":2}],"email":"sam@example.com"}`;

    assert.ok(cut(json, 10_000).length > 9_900);
    assert.ok(cut(json, 10_000, 'end').length > 9_900);
});

test('a secret is complete with its label or gone, wherever the cut falls', () => {
    for (const secret of [`Bearer ${'k'.repeat(30)}`, 'https://sam:pa"ss{word@example.com/x']) {
        const text = `{"a":"b ${secret}","id":1} done`;

        for (let limit = 1; limit < text.length; limit++) {
            for (const end of ['start', 'end']) {
                const rest = cut(text, limit, end).replace(secret, '');

                assert.doesNotMatch(rest, /kk|sam|pa"|ss\{|word/, `${end} ${limit}`);
            }
        }
    }
});

test('the output of a command and of a request never shows half a word where it is cut', async () => {
    const secret = `secret-${'9'.repeat(40)}`;
    // The word lies across the cut: the end of a command stays, and the start of an answer.
    const print = `printf '%s ' first; printf %s ${secret}; printf ' %0${24_000 - 20}d last' 0`;
    const server = createServer((_, response) => response.end(`${'a '.repeat(11_985)}${secret} last`)).listen(0, '127.0.0.1');
    await new Promise((resolve) => server.once('listening', resolve));

    try {
        const run = runner({ restore: '', url: `http://127.0.0.1:${server.address().port}` });
        const command = await run.run({ ...definition, command: print }, { isProof: true });
        const answer = await run.run({ ...definition, kind: 'request', command: null, request: { method: 'GET', path: '/', headers: {}, body: null } }, { isProof: true });

        for (const output of [command.output, run.ran[0].output, answer.output]) {
            assert.ok(output.length > 20_000);
            assert.doesNotMatch(output, /secret|99/);
        }
    } finally {
        server.close();
    }
});

test('a case is right again after the data was changed by hand', async () => {
    const run = runner({ save: 'echo first > data && cp data saved' });
    const change = { ...definition, setup: 'echo more >> data', expect: ['first\nmore'] };
    run.save();

    const first = await run.run(change, { isProof: true });
    const second = await run.run(change, { isProof: true });

    assert.equal(first.output, 'first\nmore');
    assert.equal(second.output, 'first\nmore');
});

test('a case that was right in a try is right again when Yak saves the data after it', () => {
    const tool = (words, input) => spawnSync(process.execPath, [fileURLToPath(new URL('./yak-case.mjs', import.meta.url)), ...words], { input: JSON.stringify(input), encoding: 'utf8' });
    const directory = mkdtempSync(join(workspace, 'try-'));
    const config = { url: 'http://localhost:1', workspace: directory, script: '', timeoutSeconds: 30 };
    // The folder stands for a row with a unique value: it cannot be made twice.
    const unique = { ...definition, name: 'Remove a key', setup: 'mkdir data/key', command: 'ls data', expect: ['key'] };
    const plan = { save: 'mkdir -p data && rm -rf saved && cp -r data saved', restore: 'rm -rf data && cp -r saved data', cases: [unique] };
    const file = join(directory, 'plan.json');
    writeFileSync(file, JSON.stringify(plan));

    try {
        tool(['config'], config);

        // Claude tries a plan more than once while it corrects it.
        for (const time of ['first', 'second']) {
            const tried = tool(['try', file]);
            assert.equal(tried.status, 0, `${time} try: ${tried.stdout}${tried.stderr}`);
        }

        assert.match(tool(['run'], { ...config, ...plan, action: 'save' }).stdout, /"ok":true/);
        assert.match(tool(['run'], { ...config, ...plan, action: 'prove', case: unique }).stdout, /"ok":true/);
    } finally {
        ['/tmp/yak-case.json', '/tmp/yak-case-tried.json'].forEach((path) => rmSync(path, { force: true }));
    }
});

test('a command that does not print the text is wrong on the branch and only recorded on the old code', async () => {
    const run = runner({ restore: '' });
    const missing = { ...definition, command: 'echo old; exit 3', expect: ['new'] };

    await assert.rejects(run.run(missing, { isProof: true }), /does not hold "new"/);
    assert.deepEqual((({ output, exitCode }) => ({ output, exitCode }))(await run.run(missing, { isProof: true, isBase: true })), { output: 'old', exitCode: 3 });
});

test('a test that runs many times says how often it passed', async () => {
    const run = runner({ restore: 'rm -f count' });
    const result = await run.run({ ...definition, kind: 'test', command: 'echo x >> count; test $(wc -l < count) -ne 2', runs: 3 }, { isProof: true });

    assert.match(result.output, /Passed 2 of 3 runs/);
    assert.equal(result.exitCode, 1);
});

test('a setup that fails stops the case', async () => {
    await assert.rejects(runner({ restore: '' }).run({ ...definition, setup: 'echo broken; exit 1' }, { isProof: true }), /exit code 1.*broken/);
});

test('a page is right only when it shows every text of the case', async () => {
    // Evaluates what the tool sends to the page, as the browser would, and does nothing for the other commands.
    const file = join(workspace, 'browser.mjs');
    writeFileSync(file, "const [, , , , command, expression] = process.argv; if (command === 'eval') { console.log(JSON.stringify(await (0, eval)(expression))); }");
    const script = "const caseSteps = { expectTexts: async (texts) => texts.find((text) => !'Order 12, Total 40'.includes(text)) ?? null };";
    const run = runner({ restore: '', script, browser: [process.execPath, file] });
    const page = { ...definition, kind: 'page', page: '/orders/12', command: null };

    assert.equal((await run.run({ ...page, expect: ['Order 12', 'Total'] }, { isProof: true })).ok, true);
    await assert.rejects(run.run({ ...page, expect: ['Order 12', 'Discount'] }, { isProof: true }), /The page does not show "Discount"/);
});
