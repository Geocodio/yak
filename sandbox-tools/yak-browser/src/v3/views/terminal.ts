import { escapeHtml, frameHtml, type Theme } from './frame.ts';
import { highlightJson } from './json.ts';

export type TerminalEntry = { command: string; output: string; exitCode: number; highlight: string[] };
export type ViewEntry = TerminalEntry & { typed: boolean };

const MAX_LINES = 22;

const CSS = `
.win{height:66vh;display:flex;flex-direction:column;background:var(--yak-surface);color:#f3efe6}.spacer{height:34vh}
.body{flex:1;overflow:hidden;display:flex;flex-direction:column;justify-content:flex-end;padding:20px 28px;font-family:var(--yak-font-mono);font-size:17px;line-height:1.55}
.entry{margin-bottom:14px;flex:none}.entry:last-child{margin-bottom:auto}.cmd{white-space:pre-wrap;word-break:break-word}.ps{color:var(--yak-done);font-weight:600}
.inp{outline:none;caret-color:#f3efe6}
.out{white-space:pre-wrap;word-break:break-word;margin-top:4px}.out[hidden]{display:none}
.ln{display:block;min-height:1.55em}.hl{background:rgba(196,116,74,.35);margin:0 -28px;padding:0 24px;border-left:4px solid var(--yak-accent)}
.more{color:rgba(243,239,230,.6)}.exit{color:#e8896a;margin-top:4px}
.k{color:#e6c9a8;font-weight:600}.s{color:#c9d8a8}.n{color:#8fc3df}.b{color:#c9a8e0}`;

const COLORS: Record<number, (t: Theme) => string> = {
  0: () => '#1f2428', 1: () => '#e8896a', 2: (t) => t.colors.done, 3: (t) => t.colors.accent,
  4: () => '#8fc3df', 5: () => '#c9a8e0', 6: () => '#8fd0c8', 7: () => '#f3efe6',
};

/** Escapes text and turns SGR colours (30-37, 90-97) and bold into spans; every other escape sequence is dropped. */
export function ansiToHtml(text: string, theme: Theme): string {
  const clean = text.replace(/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g, '').replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, (m) => (m.endsWith('m') ? m : ''));
  let out = '';
  let color: string | null = null;
  let bold = false;
  let last = 0;
  const emit = (s: string) => {
    if (!s) return;
    const style = `${color ? `color:${color};` : ''}${bold ? 'font-weight:700;' : ''}`;
    out += style ? `<span style="${style}">${escapeHtml(s)}</span>` : escapeHtml(s);
  };
  for (const m of clean.matchAll(/\x1b\[([0-9;]*)m/g)) {
    emit(clean.slice(last, m.index));
    last = m.index! + m[0].length;
    const codes = (m[1] || '0').split(';').map(Number);
    for (let i = 0; i < codes.length; i++) {
      const code = codes[i];
      if (code === 38 || code === 48) i += codes[i + 1] === 5 ? 1 : codes[i + 1] === 2 ? 3 : 0;
      else if (code === 0) { color = null; bold = false; }
      else if (code === 1) bold = true;
      else if (code === 22) bold = false;
      else if (code === 39) color = null;
      else if ((code >= 30 && code <= 37) || (code >= 90 && code <= 97)) color = COLORS[code % 10](theme);
    }
  }
  emit(clean.slice(last));
  return out.replace(/\x1b/g, '');
}

const stripAnsi = (s: string) => s.replace(/\x1b\][^\x07\x1b]*(?:\x07|\x1b\\)/g, '').replace(/\x1b\[[0-?]*[ -/]*[@-~]/g, '');

function renderLines(entry: ViewEntry, theme: Theme): string {
  let lines: string[];
  let json = false;
  const trimmed = entry.output.trim();
  try {
    if (!/^[[{]/.test(trimmed)) throw new Error('not json');
    lines = JSON.stringify(JSON.parse(trimmed), null, 2).split('\n');
    json = true;
  } catch {
    lines = entry.output.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n');
  }
  if (!json && trimmed === '') lines = [];
  const shown = lines.slice(0, MAX_LINES).map((line) => {
    const hit = entry.highlight.some((h) => h !== '' && stripAnsi(line).includes(h));
    const html = json ? highlightJson(line) : ansiToHtml(line, theme);
    return `<span class="ln${hit ? ' hl' : ''}"${hit ? ' data-term-highlight' : ''}>${html}</span>`;
  });
  const more = lines.length - MAX_LINES;
  if (more > 0) shown.push(`<span class="ln more">… ${more} more lines</span>`);
  if (entry.exitCode !== 0) shown.push(`<span class="exit" data-term-exit>exit ${entry.exitCode}</span>`);
  return shown.join('');
}

/**
 * The recorder-drawn terminal. Entries with typed:false are drawn complete.
 * An entry with typed:true gets an empty editable prompt ([data-term-input])
 * and a hidden output ([data-term-pending]) for the recorder to fill and reveal.
 * The last entry carries data-term-entry="last".
 */
export function terminalViewHtml(entries: ViewEntry[], theme: Theme): string {
  const rows = entries.map((e, i) => {
    const cmd = e.typed
      ? `<span class="inp" data-term-input contenteditable="plaintext-only" spellcheck="false"></span>`
      : escapeHtml(e.command);
    const out = `<div class="out"${e.typed ? ' data-term-pending hidden' : ''}>${renderLines(e, theme)}</div>`;
    return `<div class="entry"${i === entries.length - 1 ? ' data-term-entry="last"' : ''}><div class="cmd"><span class="ps">$ </span>${cmd}</div>${out}</div>`;
  });
  return frameHtml({
    title: 'Terminal', theme, css: CSS,
    body: `<div class="win"><div class="body">${rows.join('')}</div></div><div class="spacer" data-testid="caption-space"></div>`,
  });
}
