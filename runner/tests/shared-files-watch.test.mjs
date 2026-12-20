import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { createHarness, start } from './helpers/fake-sdk.mjs';
import { createSharedFilesWatch } from '../lib/shared-files-watch.mjs';

const workspace = () => {
  const root = mkdtempSync(`${tmpdir()}/shared-`);
  return { root, shared: `${root}/.yak-artifacts/shared` };
};

test('it names a new file of any type once, also when the folder did not exist', () => {
  const { shared } = workspace();
  const look = createSharedFilesWatch(shared);
  assert.deepEqual(look(), []);
  mkdirSync(shared, { recursive: true });
  writeFileSync(`${shared}/deals.csv`, 'a');
  assert.deepEqual(look(), []);
  assert.deepEqual(look(), ['deals.csv']);
  assert.deepEqual(look(), []);
});

test('it waits while a file is still being written', () => {
  const { shared } = workspace();
  mkdirSync(shared, { recursive: true });
  const look = createSharedFilesWatch(shared);
  for (const content of ['a', 'ab', 'abc']) {
    writeFileSync(`${shared}/board.html`, content);
    assert.deepEqual(look(), []);
  }
  assert.deepEqual(look(), ['board.html']);
});

test('it leaves files from before alone and names them when they change', () => {
  const { shared } = workspace();
  mkdirSync(shared, { recursive: true });
  writeFileSync(`${shared}/board.html`, 'old');
  const look = createSharedFilesWatch(shared);
  look();
  assert.deepEqual(look(), []);
  writeFileSync(`${shared}/board.html`, 'newer');
  look();
  assert.deepEqual(look(), ['board.html']);
});

test('it ignores folders and links, and survives a deleted folder', () => {
  const { shared } = workspace();
  mkdirSync(`${shared}/sub`, { recursive: true });
  const look = createSharedFilesWatch(shared);
  symlinkSync('/etc/hosts', `${shared}/hosts`);
  look();
  assert.deepEqual(look(), []);
  rmSync(shared, { recursive: true });
  assert.deepEqual(look(), []);
});

test('it names at most 20 files per look and the rest on the next', () => {
  const stamps = new Map();
  const look = createSharedFilesWatch('/shared', () => new Map(stamps));
  for (let index = 0; index < 25; index += 1) stamps.set(`${index}.csv`, '1 1');
  look();
  assert.equal(look().length, 20);
  assert.equal(look().length, 5);
  assert.equal(look().length, 0);
});

test('the runner writes one line for a changed file and none when nothing changed, and stops at idle, not at the result', async () => {
  const { root, shared } = workspace();
  const polls = [];
  const cleared = [];
  const run = createHarness({ runnerOptions: {
    setPoller: (callback, delay) => polls.push({ callback, delay }),
    clearPoller: (timer) => cleared.push(polls[timer - 1].delay),
  } });
  run.send(start({ cwd: root }));
  run.send({ type: 'user', uuid: 'u-1', text: 'go' });
  await run.tick();
  const poll = () => polls.find((entry) => entry.delay === 2_000).callback();
  mkdirSync(shared, { recursive: true });
  writeFileSync(`${shared}/board.html`, 'x');
  poll(); poll(); poll(); poll();
  const events = run.lines().filter((line) => line.event === 'shared_files_changed');
  assert.deepEqual(events, [{ type: 'runner', event: 'shared_files_changed', names: ['board.html'] }]);
  run.push({ type: 'result', subtype: 'success' });
  await run.tick();
  assert.equal(cleared.includes(2_000), false);
  run.push({ type: 'system', subtype: 'session_state_changed', state: 'idle' });
  await run.tick();
  assert.equal(cleared.includes(2_000), true);
  run.release(); run.send({ type: 'end' }); await run.exited;
});
