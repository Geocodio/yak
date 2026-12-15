import { execFileSync } from 'node:child_process';
import { createHighlighterCore, createJavaScriptRegexEngine, type HighlighterCore, type ThemeRegistrationRaw } from 'shiki';
import { diffHunks, defaultBranch } from '../gitDiff.ts';
import { escapeHtml, frameHtml, type Theme } from './frame.ts';

const git = (cwd: string, args: string[]): string => execFileSync('git', args, { cwd, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });

/** Language loaders by name; each language is imported on first use. */
const LOADERS: Record<string, () => Promise<unknown>> = {
  php: () => import('shiki/langs/php.mjs'),
  blade: () => import('shiki/langs/blade.mjs'),
  typescript: () => import('shiki/langs/typescript.mjs'),
  tsx: () => import('shiki/langs/tsx.mjs'),
  javascript: () => import('shiki/langs/javascript.mjs'),
  jsx: () => import('shiki/langs/jsx.mjs'),
  json: () => import('shiki/langs/json.mjs'),
  python: () => import('shiki/langs/python.mjs'),
  ruby: () => import('shiki/langs/ruby.mjs'),
  go: () => import('shiki/langs/go.mjs'),
  rust: () => import('shiki/langs/rust.mjs'),
  java: () => import('shiki/langs/java.mjs'),
  kotlin: () => import('shiki/langs/kotlin.mjs'),
  swift: () => import('shiki/langs/swift.mjs'),
  shellscript: () => import('shiki/langs/shellscript.mjs'),
  yaml: () => import('shiki/langs/yaml.mjs'),
  toml: () => import('shiki/langs/toml.mjs'),
  sql: () => import('shiki/langs/sql.mjs'),
  css: () => import('shiki/langs/css.mjs'),
  html: () => import('shiki/langs/html.mjs'),
  markdown: () => import('shiki/langs/markdown.mjs'),
};

const EXTENSIONS: Record<string, string> = {
  php: 'php', ts: 'typescript', mts: 'typescript', tsx: 'tsx', js: 'javascript', mjs: 'javascript', cjs: 'javascript', jsx: 'jsx',
  json: 'json', py: 'python', rb: 'ruby', go: 'go', rs: 'rust', java: 'java', kt: 'kotlin', swift: 'swift',
  sh: 'shellscript', bash: 'shellscript', yaml: 'yaml', yml: 'yaml', toml: 'toml', sql: 'sql', css: 'css',
  html: 'html', md: 'markdown',
};

/** Language name for a path, or null for plain text. `.blade.php` is Blade. */
export function languageFor(path: string): string | null {
  if (path.endsWith('.blade.php')) return 'blade';
  return EXTENSIONS[path.split('.').pop()?.toLowerCase() ?? ''] ?? null;
}

/** Light theme that matches the request view's JSON colours: keys ink-blue, strings warm brown, numbers teal-blue, booleans purple. */
function codeTheme(theme: Theme): ThemeRegistrationRaw {
  const ink = theme.colors.surface;
  const rule = (scope: string[], foreground: string, fontStyle?: string) => ({ scope, settings: { foreground, ...(fontStyle ? { fontStyle } : {}) } });
  return {
    name: 'yak-code',
    type: 'light',
    fg: theme.colors.ink,
    bg: '#ffffff',
    settings: [
      rule(['comment', 'punctuation.definition.comment'], theme.colors.muted, 'italic'),
      rule(['keyword', 'storage', 'storage.type', 'storage.modifier', 'constant.language', 'keyword.control'], '#7a4f9a', 'bold'),
      rule(['string', 'string.quoted', 'punctuation.definition.string'], '#9a5530'),
      rule(['constant.numeric', 'constant.numeric.decimal'], '#2f6f8f'),
      rule(['entity.name.function', 'support.function', 'meta.function-call', 'entity.name.type', 'entity.name.class', 'support.class', 'entity.other.inherited-class'], ink, '600'),
      rule(['variable', 'variable.other', 'variable.parameter'], theme.colors.ink),
      rule(['punctuation', 'keyword.operator'], theme.colors.muted),
    ],
  };
}

let highlighter: Promise<HighlighterCore> | null = null;
const loaded = new Set<string>();

async function highlighterFor(theme: Theme, lang: string | null): Promise<HighlighterCore> {
  highlighter ??= createHighlighterCore({ themes: [codeTheme(theme)], langs: [], engine: createJavaScriptRegexEngine() });
  const h = await highlighter;
  if (lang && !loaded.has(lang)) {
    await h.loadLanguage((await LOADERS[lang]()) as never);
    loaded.add(lang);
  }
  return h;
}

const CSS = `
.code{height:66vh;display:flex;flex-direction:column}.spacer{height:34vh}
.bar{padding:10px 28px;background:#fff;border-bottom:1px solid #ddd5c7;font-family:var(--yak-font-mono);font-size:17px;color:var(--yak-muted)}
.src{flex:1;min-height:0;overflow:auto;padding:12px 0;background:#fff;font-family:var(--yak-font-mono);line-height:1.45}
.row{display:flex;gap:16px;padding:0 28px;border-left:4px solid transparent}
.row.added{background:rgba(196,116,74,.24);border-left-color:var(--yak-accent)}
.no{flex:none;width:4ch;text-align:right;color:var(--yak-muted);opacity:.7;user-select:none}
.txt{flex:1;min-width:0;white-space:pre-wrap;word-break:break-word}`;

const TAB = 4;
const indentOf = (line: string): number => (line.match(/^[ \t]*/)![0].replace(/\t/g, ' '.repeat(TAB))).length;

export const MAX_CODE_LINES = 30;

export type CodeViewOptions = { path: string; lines: [number, number]; diff: boolean; projectRoot: string; theme: Theme };

/** Lines a..b of the committed file, highlighted, with added lines marked when `diff` is on. */
export async function codeViewHtml(opts: CodeViewOptions): Promise<string> {
  const { path, lines: [from], projectRoot, theme } = opts;
  const to = Math.min(opts.lines[1], from + MAX_CODE_LINES - 1);
  const sha = git(projectRoot, ['rev-parse', 'HEAD']).trim().slice(0, 9);
  const source = git(projectRoot, ['show', `HEAD:${path}`]).replace(/\n$/, '');
  const lang = languageFor(path);
  const h = await highlighterFor(theme, lang);
  const tokens = lang ? h.codeToTokens(source, { lang, theme: 'yak-code' }).tokens : source.split('\n').map((l) => [{ content: l, color: undefined }]);
  const added = opts.diff ? (diffHunks(projectRoot, defaultBranch(projectRoot)).get(path) ?? []) : [];
  const isAdded = (n: number) => added.some(([a, b]) => n >= a && n <= b);

  const rows = tokens.slice(from - 1, to).map((line, i) => {
    const n = from + i;
    const indent = indentOf(line.map((t) => t.content).join(''));
    let strip = true;
    const code = line.map((t) => {
      let text = t.content;
      if (strip) {
        text = text.replace(/^[ \t]+/, '');
        strip = text === '';
      }
      return text === '' ? '' : `<span style="color:${t.color ?? theme.colors.ink}">${escapeHtml(text)}</span>`;
    }).join('');
    const mark = isAdded(n) ? ' added' : '';
    const testid = mark ? ' data-testid="added"' : '';
    return `<div class="row${mark}" data-line="${n}"${testid}><span class="no">${n}</span><span class="txt" style="white-space:pre-wrap;padding-left:${indent + TAB}ch;text-indent:-${TAB}ch">${code}</span></div>`;
  });
  const title = `${path} · read from git at ${sha}`;
  const body = `<div class="code" data-testid="code"><div class="bar">${escapeHtml(title)}</div><div class="src" style="font-size:min(17px,calc(52vh / ${Math.max(rows.length, 1) * 1.45}))">${rows.join('')}</div></div><div class="spacer" data-testid="caption-space"></div>`;
  return frameHtml({ title, theme, css: CSS, body });
}
