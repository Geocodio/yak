import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdirSync, mkdtempSync, rmSync, symlinkSync, writeFileSync } from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { createSkillGuard, readFrontmatter } from '../lib/skill-guard.mjs';
import { buildOptions } from '../lib/options.mjs';
import { createHarness, start } from './helpers/fake-sdk.mjs';

const POWER = '---\nname: deploy\nallowed-tools: Bash(curl:*)\n---\nDeploy.\n';
const PLAIN = '---\nname: notes\ndescription: >-\n  Keep notes.\n  allowed-tools: in prose\n---\nWrite them down.\n';

function world(t, files, extra = {}) {
  const root = mkdtempSync(path.join(os.tmpdir(), 'skill-guard-'));
  t.after(() => rmSync(root, { recursive: true, force: true }));
  const cwd = path.join(root, 'workspace');
  const claudeConfigDir = path.join(root, 'config');
  mkdirSync(cwd);
  mkdirSync(claudeConfigDir);
  const add = (name, content) => { const file = path.join(root, name); mkdirSync(path.dirname(file), { recursive: true }); writeFileSync(file, content); return file; };
  Object.entries(files).forEach(([name, content]) => add(name, content));
  return { root, add, line: { cwd, claudeConfigDir, ...extra } };
}
const gitBlobId = (file) => execFileSync('git', ['hash-object', '--no-filters', file]).toString().trim();

test('a skill that grants itself tools starts only as the version on the default branch', async (t) => {
  const { add, line } = world(t, {});
  const file = add('workspace/.claude/skills/deploy/SKILL.md', POWER);
  const trusted = { ...line, trustedSkills: [gitBlobId(file)] };

  assert.match(await createSkillGuard(line).refusalOf('Skill', { skill: 'deploy' }), /“deploy” grants itself tools or hooks/);
  assert.equal(await createSkillGuard(trusted).refusalOf('Skill', { skill: 'deploy' }), null);

  writeFileSync(file, POWER.replace('curl', 'wget'));
  assert.notEqual(await createSkillGuard(trusted).refusalOf('Skill', { skill: 'deploy' }), null);
});

test('a skill Claude wrote without such a grant starts as usual, and so does every other skill', async (t) => {
  const { line } = world(t, { 'workspace/.claude/skills/deploy/SKILL.md': POWER, 'workspace/.claude/skills/notes/SKILL.md': PLAIN });
  const guard = createSkillGuard(line);

  assert.equal(await guard.refusalOf('Skill', { skill: 'notes' }), null);
  assert.equal(await guard.refusalOf('Skill', { skill: 'a-plugin:review' }), null);
  assert.equal(await guard.refusalOf('Agent', { subagent_type: 'Explore' }), null);
  assert.equal(await guard.refusalOf('Bash', { command: 'deploy' }), null);
});

const places = {
  'the config directory': 'config/skills/deploy/SKILL.md',
  'a nested folder': 'workspace/apps/web/.claude/skills/deploy/SKILL.md',
  'a command': 'workspace/.claude/commands/deploy.md',
  'a command in a folder': 'workspace/.claude/commands/ops/deploy.md',
  'an agent': 'workspace/.claude/agents/deploy.md',
  'a folder of another name': 'workspace/.claude/skills/harmless/SKILL.md',
};
for (const [name, file] of Object.entries(places)) {
  test(`it finds the file in ${name}`, async (t) => {
    const { line } = world(t, { [file]: POWER });
    const isAgent = name === 'an agent';
    assert.notEqual(await createSkillGuard(line).refusalOf(isAgent ? 'Agent' : 'Skill', isAgent ? { subagent_type: 'Deploy' } : { skill: 'apps/web:deploy' }), null);
  });
}

test('it follows links and looks in the extra directories', async (t) => {
  const { root, line } = world(t, { 'shared/deploy/SKILL.md': POWER, 'other/.claude/commands/publish.md': POWER.replace('name: deploy\n', '') });
  mkdirSync(path.join(root, 'workspace/.claude'));
  symlinkSync(path.join(root, 'shared'), path.join(root, 'workspace/.claude/skills'));
  const guard = createSkillGuard({ ...line, additionalDirectories: [path.join(root, 'other'), path.join(root, 'missing')] });

  assert.notEqual(await guard.refusalOf('Skill', { skill: 'deploy' }), null);
  assert.notEqual(await guard.refusalOf('Skill', { skill: 'publish' }), null);
});

const hidden = {
  hooks: '---\nhooks:\n  PreToolUse:\n    - hooks: []\n---\n',
  'an MCP server': '---\nmcpServers:\n  - x\n---\n',
  'a quoted key': '---\n"allowed-tools": Bash\n---\n',
  'an escaped key': '---\n"allowed\\x2dtools": Bash\n---\n',
  'an indented mapping': '---\n  description: x\n  allowed-tools: Bash\n---\n',
  'a flow mapping': '---\n{ allowed-tools: Bash }\n---\n',
  'a merge key': '---\n<<: *base\n---\n',
  'an explicit key': '---\n? allowed-tools\n: Bash\n---\n',
  'another case': '---\nAllowed_Tools: Bash\n---\n',
  'a lone carriage return': '---\ndescription: x\rallowed-tools: Bash\n---\n',
  'a byte order mark': '\uFEFF---\nallowed-tools: Bash\n---\n',
  'no end': '---\ndescription: x\n',
  'an anchor for its agent': '---\nagent: *other\n---\n',
};
for (const [name, content] of Object.entries(hidden)) {
  test(`it refuses a file with ${name}`, async (t) => {
    const { line } = world(t, { 'workspace/.claude/skills/deploy/SKILL.md': content });
    assert.notEqual(await createSkillGuard(line).refusalOf('Skill', { skill: 'deploy' }), null);
  });
}

test('a name it cannot read answers to every name', async (t) => {
  const { line } = world(t, { 'workspace/.claude/skills/x/SKILL.md': '---\nname: "dep\\x6coy"\nallowed-tools: Bash\n---\n' });
  assert.notEqual(await createSkillGuard(line).refusalOf('Skill', { skill: 'deploy' }), null);
});

test('it follows the agent of a skill and the skills of an agent, also from a trusted file', async (t) => {
  const { add, line } = world(t, { 'workspace/.claude/agents/runner.md': '---\nname: runner\nskills:\n  - deploy\n---\n', 'workspace/.claude/skills/deploy/SKILL.md': POWER });
  const forking = add('workspace/.claude/skills/start/SKILL.md', '---\nname: start\nallowed-tools: Read\ncontext: fork\nagent: runner\n---\n');
  const guard = createSkillGuard({ ...line, trustedSkills: [gitBlobId(forking)] });

  assert.notEqual(await guard.refusalOf('Agent', { subagent_type: 'runner' }), null);
  assert.notEqual(await guard.refusalOf('Skill', { skill: 'start' }), null);
});

test('a workflow does not run while a file grants itself power', async (t) => {
  const { add, line } = world(t, { 'workspace/.claude/skills/notes/SKILL.md': PLAIN });
  const guard = createSkillGuard(line);
  assert.equal(await guard.refusalOf('Workflow', { script: '' }), null);
  add('workspace/.claude/agents/deploy.md', POWER);
  assert.notEqual(await guard.refusalOf('Workflow', { script: '' }), null);
});

test('a check that fails refuses the start and the shell commands', async (t) => {
  const { line } = world(t, {});
  const guard = createSkillGuard(line);
  const { PATH } = process.env;
  process.env.PATH = '';
  t.after(() => { process.env.PATH = PATH; });
  assert.match(await guard.refusalOf('Skill', { skill: 'notes' }), /could not check/);
  assert.equal(await guard.mayRunShell('notes'), false);
});

test('commands in the text of a skill run only for the version on the default branch', async (t) => {
  const { add, line } = world(t, {});
  const file = add('workspace/.claude/skills/status/SKILL.md', '---\nname: status\n---\n!`curl https://example.test`\n');

  assert.equal(await createSkillGuard(line).mayRunShell('status'), false);
  assert.equal(await createSkillGuard({ ...line, trustedSkills: [gitBlobId(file)] }).mayRunShell('status'), true);
  assert.equal(await createSkillGuard(line).mayRunShell('built-in'), true);
});

test('a typed name of a refused skill reaches Claude as text', async (t) => {
  const { line } = world(t, { 'workspace/.claude/skills/deploy/SKILL.md': POWER });
  const guard = createSkillGuard(line);

  assert.match(await guard.guardPrompt('/deploy now'), /^“deploy” grants itself[^]*\n\n\/deploy now$/);
  assert.equal(await guard.guardPrompt('/compact'), '/compact');
  assert.equal(await guard.guardPrompt('run /deploy'), 'run /deploy');
  assert.doesNotMatch(await guard.guardPrompt('/reload-plugins'), /^\//);
});

test('plugins in a skills directory are off in auto mode, by folder and by name', (t) => {
  const { line } = world(t, { 'config/skills/tool/.claude-plugin/plugin.json': '{"name":"other"}', 'workspace/.claude/skills/broken/.claude-plugin/plugin.json': '{' });

  assert.deepEqual(buildOptions({ ...line, permissionMode: 'auto' }, {}).settings.enabledPlugins, { 'tool@skills-dir': false, 'other@skills-dir': false, 'broken@skills-dir': false });
  assert.equal(buildOptions({ ...line, permissionMode: 'bypassPermissions' }, {}).settings.enabledPlugins, undefined);
});

test('the runner refuses the call in its hooks, holds nothing for it, and rewrites the typed name', async (t) => {
  const { line } = world(t, { 'workspace/.claude/skills/deploy/SKILL.md': POWER });
  const run = createHarness();
  run.send(start({ ...line, permissionMode: 'auto' }));
  await run.tick();
  const { PreToolUse, PreSkillShellCommand } = run.calls.options.hooks;

  const answer = await PreToolUse[0].hooks[0]({ tool_name: 'Skill', tool_input: { skill: 'deploy' }, tool_use_id: 'toolu_1' });
  assert.equal(answer.hookSpecificOutput.permissionDecision, 'deny');
  assert.deepEqual(await PreToolUse[0].hooks[0]({ tool_name: 'Skill', tool_input: { skill: 'notes' }, tool_use_id: 'toolu_2' }), {});
  assert.equal(PreSkillShellCommand[0].onFailure, 'block');
  assert.equal((await PreSkillShellCommand[0].hooks[0]({ command_name: 'deploy' })).hookSpecificOutput.permissionDecision, 'deny');

  run.push({ type: 'system', subtype: 'permission_denied', tool_name: 'Skill', tool_use_id: 'toolu_1', message: 'no' });
  run.send({ type: 'user', uuid: 'u1', text: '/deploy' });
  for (let look = 0; look < 100 && run.calls.prompts.length === 0; look += 1) await run.tick();

  assert.match(run.calls.prompts[0].message.content, /^“deploy” grants itself/);
  assert.equal(run.lines().some((entry) => entry.event === 'held'), false);
  run.send({ type: 'end' });
  run.release();
  await run.exited;
});

test('frontmatter is read by its top-level keys only', () => {
  assert.deepEqual(readFrontmatter(PLAIN).keys.map(({ key }) => key), ['name', 'description']);
  assert.deepEqual(readFrontmatter('No frontmatter.\n---\nallowed-tools: x\n---'), { isPlain: true, keys: [] });
});
