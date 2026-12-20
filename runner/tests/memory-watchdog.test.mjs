import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHarness, start } from './helpers/fake-sdk.mjs';
import { topMemoryUsers, formatMemoryWarning, readCgroupMemory } from '../lib/memory-watchdog.mjs';

const GB = 1024 ** 3;
const LIMIT = 8 * GB;

function watchdog(usage) {
  const state = { used: usage, throwOnRead: false, limit: LIMIT, polls: [], cleared: 0 };
  const options = {
    readMemory: () => { if (state.throwOnRead) throw new Error('unreadable'); return { usedBytes: state.used, limitBytes: state.limit }; },
    listMemoryProcesses: () => [
      { command: 'node', rssBytes: 6 * GB }, { command: 'node', rssBytes: 0.1 * GB }, { command: 'php', rssBytes: 0.7 * GB },
    ],
    // The shared files watch uses the same poller with another delay.
    setPoller: (callback, delay) => { if (delay !== 5_000) return 'other'; state.polls.push({ callback, delay }); return state.polls.length; },
    clearPoller: (timer) => { if (timer !== 'other') state.cleared += 1; },
    newUuid: () => 'steer-1',
  };
  return { state, options, poll: () => state.polls.at(-1).callback() };
}

const begin = async (run) => { run.send(start()); run.send({ type: 'user', uuid: 'u-1', text: 'go' }); await run.tick(); };
const steers = (run) => run.calls.prompts.filter((prompt) => prompt.uuid === 'steer-1');
const events = (run) => run.lines().filter((line) => line.event === 'memory_pressure');

test('it warns once when usage crosses the threshold, with a steer and a runner event', async () => {
  const dog = watchdog(7 * GB);
  const run = createHarness({ runnerOptions: dog.options });
  await begin(run);
  assert.equal(dog.state.polls[0].delay, 5_000);
  dog.poll();
  await run.tick();
  assert.equal(steers(run).length, 1);
  assert.equal(steers(run)[0].priority, 'now');
  assert.match(steers(run)[0].message.content, /^Yak: the sandbox is using 7\.0 GB of its 8\.0 GB memory limit\. Largest: node ×2 \(6\.1 GB\), php ×1 \(0\.7 GB\)\./);
  const [event] = events(run);
  assert.equal(event.uuid, steers(run)[0].uuid);
  assert.equal(event.usedBytes, 7 * GB);
  assert.equal(event.limitBytes, LIMIT);
  assert.deepEqual(event.top.map((group) => [group.command, group.count]), [['node', 2], ['php', 1]]);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it does not repeat while usage stays high, and warns again after dropping below 70 percent', async () => {
  const dog = watchdog(7 * GB);
  const run = createHarness({ runnerOptions: dog.options });
  await begin(run);
  dog.poll(); dog.poll();
  dog.state.used = 6 * GB; dog.poll(); // between 70% and 85%: still the same episode
  dog.state.used = 7 * GB; dog.poll();
  await run.tick();
  assert.equal(events(run).length, 1);
  dog.state.used = 5 * GB; dog.poll();
  dog.state.used = 7 * GB; dog.poll();
  await run.tick();
  assert.equal(events(run).length, 2);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it honours a custom threshold from start', async () => {
  const dog = watchdog(6 * GB);
  const run = createHarness({ runnerOptions: dog.options });
  run.send(start({ memoryWarnRatio: 0.5 }));
  run.send({ type: 'user', uuid: 'u-1', text: 'go' });
  await run.tick();
  dog.poll();
  await run.tick();
  assert.equal(events(run).length, 1);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it does nothing without a limit or when the reader throws', async () => {
  const dog = watchdog(8 * GB);
  const run = createHarness({ runnerOptions: dog.options });
  await begin(run);
  dog.state.limit = null; dog.poll();
  dog.state.limit = LIMIT; dog.state.throwOnRead = true; dog.poll();
  await run.tick();
  assert.equal(events(run).length, 0);
  assert.equal(steers(run).length, 0);
  run.release(); run.send({ type: 'end' });
  assert.equal(await run.exited, 0);
});

test('it stops polling when the turn ends', async () => {
  const dog = watchdog(1 * GB);
  const run = createHarness({ messages: [{ type: 'result', subtype: 'success' }], runnerOptions: dog.options });
  await begin(run);
  assert.equal(dog.state.cleared >= 1, true);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it watches again when Claude writes on after a result', async () => {
  const dog = watchdog(1 * GB);
  const run = createHarness({ messages: [{ type: 'result', subtype: 'success' }], runnerOptions: dog.options });
  await begin(run);
  const polls = dog.state.polls.length;
  run.push({ type: 'assistant', message: { content: [{ type: 'tool_use', id: 't1', name: 'Bash', input: {} }] } });
  await run.tick();
  assert.equal(dog.state.polls.length, polls + 1);
  dog.state.used = 7 * GB; dog.poll();
  await run.tick();
  assert.equal(events(run).length, 1);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it warns once while memory stays high across a mid-reply result', async () => {
  const dog = watchdog(7 * GB);
  const run = createHarness({ runnerOptions: dog.options });
  await begin(run);
  dog.poll();
  await run.tick();
  run.push({ type: 'result', subtype: 'error_during_execution' });
  run.push({ type: 'assistant', message: { content: [{ type: 'tool_use', id: 't1', name: 'Bash', input: {} }] } });
  await run.tick();
  dog.poll(); dog.poll();
  await run.tick();
  assert.equal(events(run).length, 1);
  run.release(); run.send({ type: 'end' }); await run.exited;
});

test('it groups processes by command and keeps the top five by RSS', () => {
  const users = [
    ...Array.from({ length: 3 }, () => ({ command: 'node', rssBytes: 100 })),
    ...['a', 'b', 'c', 'd', 'e'].map((command, index) => ({ command, rssBytes: 10 + index })),
  ];
  const top = topMemoryUsers(users);
  assert.equal(top.length, 5);
  assert.deepEqual(top[0], { command: 'node', count: 3, rssBytes: 300 });
  assert.equal(top.some((group) => group.command === 'a'), false);
});

test('it formats the warning with one decimal and no em dashes', () => {
  const text = formatMemoryWarning(7 * GB, 8 * GB, [{ command: 'node', count: 75, rssBytes: 6.1 * GB }]);
  assert.match(text, /using 7\.0 GB of its 8\.0 GB memory limit\. Largest: node ×75 \(6\.1 GB\)\. If memory runs out/);
  assert.equal(text.includes('—'), false);
});

test('it reads cgroup files and treats "max" as no limit', async () => {
  const { mkdtempSync, writeFileSync } = await import('node:fs');
  const { tmpdir } = await import('node:os');
  const root = mkdtempSync(`${tmpdir()}/cg-`);
  writeFileSync(`${root}/memory.current`, '1024\n');
  writeFileSync(`${root}/memory.max`, 'max\n');
  assert.deepEqual(readCgroupMemory(root), { usedBytes: 1024, limitBytes: null });
  writeFileSync(`${root}/memory.max`, '4096\n');
  assert.equal(readCgroupMemory(root).limitBytes, 4096);
});

test('it subtracts inactive_file from memory.current and falls back when memory.stat is missing', async () => {
  const { mkdtempSync, writeFileSync } = await import('node:fs');
  const { tmpdir } = await import('node:os');
  const root = mkdtempSync(`${tmpdir()}/cg-`);
  writeFileSync(`${root}/memory.current`, '1000\n');
  writeFileSync(`${root}/memory.max`, '4096\n');
  assert.equal(readCgroupMemory(root).usedBytes, 1000);
  writeFileSync(`${root}/memory.stat`, 'anon 1\ninactive_file 300\nactive_file 5\n');
  assert.equal(readCgroupMemory(root).usedBytes, 700);
  writeFileSync(`${root}/memory.stat`, 'inactive_file 5000\n');
  assert.equal(readCgroupMemory(root).usedBytes, 0);
});
