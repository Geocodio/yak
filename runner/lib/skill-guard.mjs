// Skills, commands and agents that grant themselves power. Their files can pre-approve tools (`allowed-tools`), run hooks
// and run shell commands while they load, all of it past the classifier of auto mode, and Claude Code reads a changed file
// at once. A file that is on the default branch was reviewed there; any other one, such as one Claude wrote, may not use
// what grants power. Claude can still read such a file and follow its steps, each one judged as usual.
import { execFile } from 'node:child_process';
import { createHash } from 'node:crypto';
import { readFileSync, readdirSync, realpathSync, statSync } from 'node:fs';
import path from 'node:path';

const FIND_TIMEOUT_MS = 20_000;
const MAX_FILES = 5_000;
const REFUSED = 'grants itself tools or hooks and is not the version on the default branch, so it cannot be started here. Read its file and follow the steps yourself.';

// Frontmatter that grants nothing. Every other key, also one this list does not know, counts as power.
const HARMLESS_KEYS = new Set(['name', 'description', 'when-to-use', 'argument-hint', 'arguments', 'disable-model-invocation', 'user-invocable', 'disallowed-tools', 'disallowedtools',
  'model', 'effort', 'paths', 'metadata', 'license', 'compatibility', 'version', 'author', 'category', 'tags', 'context', 'background', 'shell', 'color', 'tools', 'maxturns', 'isolation', 'agent', 'skills']);
// The agent a skill runs in and the skills an agent loads start without a call of their own, so they are read as names.
const STARTING_KEYS = ['agent', 'skills'];

const lastSegment = (name) => String(name).split(':').at(-1).trim().replace(/^[/@]/, '').toLowerCase();
const blobId = (content) => createHash('sha1').update(`blob ${content.length}\0`).update(content).digest('hex');

// The top-level keys of a file's frontmatter with their text. isPlain is false for YAML this simple reading cannot follow.
export function readFrontmatter(text) {
  const lines = text.replace(/^\uFEFF/, '').trimStart().split(/\r\n|[\n\r\u0085\u2028\u2029]/);
  const keys = [];
  if (!lines[0].startsWith('---')) return { isPlain: true, keys };
  if (lines[0].trim() !== '---') return { isPlain: false, keys };
  for (const line of lines.slice(1)) {
    if (line.trimEnd() === '---') return { isPlain: true, keys };
    if (line.trim() === '' || line.startsWith('#')) continue;
    const key = /^([A-Za-z][\w-]*):(?=\s|$)/.exec(line);
    if (key) keys.push({ key: key[1].toLowerCase().replaceAll('_', '-'), text: line.slice(key[0].length) });
    // An indented line or a list item belongs to the key above it.
    else if (keys.length > 0 && /^(\s|- )/.test(line)) keys.at(-1).text += `\n${line}`;
    else return { isPlain: false, keys };
  }
  return { isPlain: false, keys };
}

// Every name the file can be called by, or '*' when its frontmatter may name it in a way this cannot read.
function namesOf(file, frontmatter, content) {
  const names = [lastSegment(path.basename(file).replace(/\.md$/i, '')), lastSegment(path.basename(path.dirname(file)))];
  for (const { key, text } of frontmatter.keys) {
    if (key !== 'name') continue;
    const plain = /^\s*(["']?)([\w .:@/-]+)\1\s*$/.exec(text);
    names.push(plain ? lastSegment(plain[2]) : '*');
  }
  return frontmatter.isPlain || !/name|\\/i.test(content) ? names : [...names, '*'];
}

function findClaudeDirectories(roots) {
  return new Promise((resolve, reject) => {
    execFile('find', [...roots.map((root) => `${root.replace(/\/+$/, '')}/`), '-name', '.git', '-prune', '-o', '-name', '.claude', '-print0'],
      { timeout: FIND_TIMEOUT_MS, maxBuffer: 16 * 1024 * 1024 }, (error, stdout) => {
        // find exits 1 when it may not enter a directory; Claude Code may not either.
        if (error && (error.killed || typeof error.code !== 'number')) reject(error);
        else resolve(stdout.split('\0').filter(Boolean));
      });
  });
}

const isMissing = (error) => error?.code === 'ENOENT' || error?.code === 'ENOTDIR';
function ignoreMissing(read, otherwise) {
  try { return read(); } catch (error) { if (isMissing(error)) return otherwise; throw error; }
}

export function createSkillGuard(start) {
  const cwd = start.cwd || '/workspace';
  const configDirectory = start.claudeConfigDir || '/home/yak/.claude';
  const trusted = new Set(Array.isArray(start.trustedSkills) ? start.trustedSkills : []);

  function filesUnder(directory, kind, seen, files, depth = 0) {
    const real = ignoreMissing(() => realpathSync(directory), null);
    if (real === null || seen.has(`${kind}:${real}`)) return;
    seen.add(`${kind}:${real}`);
    for (const name of ignoreMissing(() => readdirSync(directory), [])) {
      const file = path.join(directory, name);
      const stat = ignoreMissing(() => statSync(file), null);
      if (stat?.isDirectory()) filesUnder(file, kind, seen, files, depth + 1);
      // Inside a skill's folder only SKILL.md starts something; the other files are what it refers to.
      else if (stat?.isFile() && /\.md$/i.test(name) && (kind !== 'skills' || depth === 0 || /^skill\.md$/i.test(name))) files.push({ file, kind });
      if (files.length > MAX_FILES || seen.size > MAX_FILES) throw new Error('too many skill files');
    }
  }

  async function scan() {
    const parents = [];
    for (let directory = path.dirname(cwd); directory !== path.dirname(directory); directory = path.dirname(directory)) parents.push(path.join(directory, '.claude'));
    const roots = [cwd, ...(start.additionalDirectories ?? [])].filter((root) => ignoreMissing(() => statSync(root), null) !== null);
    const directories = [configDirectory, ...parents, ...(roots.length > 0 ? await findClaudeDirectories(roots) : [])];
    const files = [];
    const seen = new Set();
    for (const directory of directories) for (const kind of ['skills', 'commands', 'agents']) filesUnder(path.join(directory, kind), kind, seen, files);
    return files.flatMap(({ file, kind }) => {
      const content = ignoreMissing(() => readFileSync(file), null);
      if (content === null) return [];
      const frontmatter = readFrontmatter(content.toString('utf8'));
      const isTrusted = trusted.has(blobId(content));
      return [{ kind, isTrusted, names: namesOf(file, frontmatter, content.toString('utf8')), hasPower: !isTrusted && (!frontmatter.isPlain || frontmatter.keys.some(({ key, text }) => !HARMLESS_KEYS.has(key) || (STARTING_KEYS.includes(key) && /[^\w\s.:@/,[\]"'-]/.test(text)))),
        starts: frontmatter.keys.filter(({ key }) => STARTING_KEYS.includes(key)).flatMap(({ text }) => text.split(/[\s,[\]"']+/).filter((word) => word !== '' && word !== '-').map(lastSegment)) }];
    });
  }

  const answersTo = (entry, name) => entry.names.includes('*') || entry.names.includes(name);
  // Whether starting this name starts a file that grants itself power, also through the files it names in turn.
  function startsPower(entries, name, visited = new Set()) {
    if (visited.has(name)) return false;
    visited.add(name);
    return entries.some((entry) => answersTo(entry, name) && (entry.hasPower || entry.starts.some((next) => startsPower(entries, next, visited))));
  }

  // Why a tool call may not start its skill or agent, or null. A look that fails refuses.
  async function refusalOf(toolName, input) {
    if (!['Skill', 'SlashCommand', 'Agent', 'Task', 'Workflow'].includes(toolName)) return null;
    try {
      const entries = await scan();
      // A workflow starts agents that no call names.
      if (toolName === 'Workflow') return entries.some((entry) => entry.hasPower) ? `A skill or agent here ${REFUSED} Workflows cannot run meanwhile.` : null;
      const called = toolName === 'Agent' || toolName === 'Task' ? input?.subagent_type ?? 'general-purpose' : input?.skill ?? input?.command ?? input?.name;
      if (typeof called !== 'string') return entries.some((entry) => entry.hasPower) ? `This ${REFUSED}` : null;
      const name = lastSegment(called.trim().split(/\s/)[0]);
      return startsPower(entries, name) ? `“${name}” ${REFUSED}` : null;
    } catch {
      return 'Yak could not check the skills and agents of this session. Do the work without starting one.';
    }
  }

  // Whether a skill may run the shell commands in its text while it loads: nothing else judges them in auto mode.
  async function mayRunShell(commandName) {
    try {
      const name = lastSegment(commandName);
      return !(await scan()).some((entry) => !entry.isTrusted && answersTo(entry, name));
    } catch {
      return false;
    }
  }

  // A message that starts with a skill's name starts it without a tool call. With text in front Claude reads the name
  // and has to call the Skill tool, or read the file.
  async function guardPrompt(text) {
    const typed = typeof text === 'string' ? /^\s*\/(\S+)/.exec(text) : null;
    if (typed === null) return text;
    const refusal = lastSegment(typed[1]) === 'reload-plugins' ? 'Plugins cannot be loaded again in this session.' : await refusalOf('Skill', { skill: typed[1] });
    return refusal === null ? text : `${refusal}\n\n${text}`;
  }

  return { refusalOf, mayRunShell, guardPrompt };
}

// A folder with a plugin manifest under a skills directory loads as a plugin, with its hooks and servers, when a session
// starts. The one in the config directory asks nobody, so the session's own settings turn every such plugin off.
export function skillsDirectoryPluginsOff(start) {
  const off = {};
  for (const directory of [path.join(start.claudeConfigDir || '/home/yak/.claude', 'skills'), path.join(start.cwd || '/workspace', '.claude', 'skills')]) {
    for (const folder of ignoreMissing(() => readdirSync(directory), [])) {
      const manifest = ignoreMissing(() => readFileSync(path.join(directory, folder, '.claude-plugin', 'plugin.json'), 'utf8'), null);
      if (manifest === null) continue;
      off[`${folder}@skills-dir`] = false;
      try {
        const { name } = JSON.parse(manifest.replace(/^\uFEFF/, ''));
        if (typeof name === 'string') off[`${name}@skills-dir`] = false;
      } catch { /* a manifest that is not JSON loads nothing */ }
    }
  }
  return off;
}
