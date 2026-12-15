import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readRemote } from './readRemote.ts';

const answer = (body, status = 200) => async () => new Response(JSON.stringify(body), { status });

test('asks again while the job has no answer yet', async () => {
    const bodies = [{ state: 'loading' }, { state: 'loading' }, { state: 'ready', pullRequests: [] }];
    const waits = [];
    const result = await readRemote('/x', { fetcher: async () => new Response(JSON.stringify(bodies.shift())), wait: async (milliseconds) => void waits.push(milliseconds) });

    assert.equal(result.state, 'ready');
    assert.equal(waits.length, 2);
});

test('returns a refreshing, cached or unreachable answer as it is', async () => {
    for (const state of ['ready', 'refreshing', 'unreachable']) {
        assert.equal((await readRemote('/x', { fetcher: answer({ state }) })).state, state);
    }
});

test('returns the body of a 503 that names the failure', async () => {
    assert.equal((await readRemote('/x', { fetcher: answer({ state: 'unreachable', error: 'github_unavailable' }, 503) })).error, 'github_unavailable');
});

test('fails on any other error status', async () => {
    await assert.rejects(readRemote('/x', { fetcher: answer({}, 404) }));
});
