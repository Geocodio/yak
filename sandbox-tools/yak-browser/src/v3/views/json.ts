import { escapeHtml } from './frame.ts';

const FOLD = '__FOLD__';
const TOKEN = /(&quot;(?:[^&]|&(?!quot;))*?&quot;)(\s*:)?|\b(true|false|null)\b|(-?\b\d+(?:\.\d+)?\b)/g;

/** Escapes and colours pretty-printed JSON: k keys, s strings, n numbers, b booleans and null. */
export function highlightJson(pretty: string): string {
  return escapeHtml(pretty)
    .replace(TOKEN, (_m, str: string | undefined, colon: string | undefined, word: string | undefined, num: string | undefined) => {
      if (str !== undefined) {
        const fold = str.match(new RegExp(`^&quot;${FOLD}(\\d+)&quot;$`));
        if (fold && !colon) {
          return `<span class="f">[ ${fold[1]} result${fold[1] === '1' ? '' : 's'}, folded ]</span>`;
        }
        return `<span class="${colon ? 'k' : 's'}">${str}</span>${colon ?? ''}`;
      }
      return `<span class="${word !== undefined ? 'b' : 'n'}">${word ?? num}</span>`;
    });
}

/** Replaces arrays of objects longer than maxItems with a fold marker so the changed parts stay on screen. */
export function foldArrays(value: unknown, maxItems = 1): unknown {
  if (Array.isArray(value)) {
    if (value.length > maxItems && typeof value[0] === 'object' && value[0] !== null) {
      return `${FOLD}${value.length}`;
    }
    return value.map((v) => foldArrays(v, maxItems));
  }
  if (value && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, foldArrays(v, maxItems)]));
  }
  return value;
}

const norm = (line: string) => line.trim().replace(/,$/, '');
const isStructural = (t: string) => t === '' || t === '{' || t === '}' || t === '[' || t === ']';

/** Marks the new lines that are absent from the old ones. Compares trimmed lines without a trailing comma. */
export function markChanged(newLines: string[], oldLines: string[]): boolean[] {
  const old = new Set(oldLines.map(norm));
  return newLines.map((line) => {
    const t = norm(line);
    return !isStructural(t) && !old.has(t);
  });
}

/** The dotted key path of each line of JSON.stringify(value, null, 2); null for closing lines. */
export function linePaths(lines: string[]): (string | null)[] {
  const ctx: { path: string[]; isArray: boolean; next: number }[] = [];
  return lines.map((line, i) => {
    const depth = line.length - line.trimStart().length >> 1;
    const t = line.trim();
    if (i === 0) {
      ctx[0] = { path: [], isArray: t.startsWith('['), next: 0 };
      return null;
    }
    if (t.startsWith('}') || t.startsWith(']')) {
      return null;
    }
    const parent = ctx[depth - 1];
    const key = t.match(/^("(?:[^"\\]|\\.)*"):/);
    const seg = parent.isArray ? String(parent.next++) : JSON.parse(key![1]);
    const path = [...parent.path, seg];
    if (/[{[]$/.test(t)) {
      ctx[depth] = { path, isArray: t.endsWith('['), next: 0 };
    }
    return path.join('.');
  });
}
