import type { ExportedRequest, ExportedResponse } from '../walkthroughData.ts';
import { escapeHtml, frameHtml, type Theme } from './frame.ts';
import { foldArrays, highlightJson, linePaths, markChanged } from './json.ts';

const REASONS: Record<number, string> = {
  200: 'OK', 201: 'Created', 204: 'No Content', 400: 'Bad Request', 401: 'Unauthorized', 403: 'Forbidden',
  404: 'Not Found', 422: 'Unprocessable Content', 429: 'Too Many Requests', 500: 'Internal Server Error',
};
const CUT_NOTE = 'Body cut at 1,024 KB';
const FOOTER = 'Same request sent to both versions of the code. Highlighted lines differ from the old response. Responses are unedited; long result lists are folded.';

const CSS = `
.app{height:100vh;display:flex;flex-direction:column}
.name{padding:18px 28px;background:#fff;border-bottom:1px solid #ddd5c7;font-family:var(--yak-font-display);font-size:24px;font-weight:700}
.line{display:flex;gap:12px;align-items:center;padding:12px 28px;background:#fff;border-bottom:1px solid #ddd5c7;font-family:var(--yak-font-mono);font-size:17px}
.m{background:var(--yak-surface);color:#fff;border-radius:6px;padding:3px 10px;font-weight:600}
.key{margin-left:auto;font-family:var(--yak-font-body);font-size:15px;color:var(--yak-muted);background:#ece5d9;border-radius:999px;padding:4px 12px}
.stage{flex:none;display:grid;grid-auto-flow:column;grid-auto-columns:max-content;justify-content:start;align-items:start}.spacer{flex:1;min-height:33vh}
.col{padding:18px 28px;max-width:50vw}.col+.col{border-left:2px solid #ddd5c7;background:#fbf8f3}
.lab{font-size:14px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--yak-muted);margin-bottom:10px}
.st{font-family:var(--yak-font-mono);font-size:18px;font-weight:600;margin-bottom:10px}.ok{color:#4d6a2c}.bad{color:#a6491f}
pre{margin:0;font-family:var(--yak-font-mono);font-size:15px;line-height:1.6;white-space:pre-wrap;word-break:break-word}
.hd{color:var(--yak-surface)}.ln{display:block}.hl{background:rgba(196,116,74,.24);margin:0 -28px;padding:0 24px;border-left:4px solid var(--yak-accent)}
.f{color:var(--yak-muted)}.k{color:var(--yak-surface);font-weight:600}.s{color:#9a5530}.n{color:#2f6f8f}.b{color:#7a4f9a}
.note{font-family:var(--yak-font-body);font-size:15px;color:var(--yak-muted);margin:10px 0}
.foot{padding:10px 28px;background:#fff;border-top:1px solid #ddd5c7;font-size:14px;color:var(--yak-muted)}`;

function statusLine(r: ExportedResponse): string {
  if (r.status === null) {
    return `<div class="st bad">${escapeHtml(r.state)}</div>`;
  }
  const reason = REASONS[r.status];
  return `<div class="st ${r.status < 400 ? 'ok' : 'bad'}">${r.status}${reason ? ` ${reason}` : ''}</div>`;
}

const isText = (type: string | null) => type === null || /^text\/|json|xml|javascript|x-www-form-urlencoded/i.test(type);

/** Pretty JSON lines when the body parses, else null. */
function jsonLines(body: string): string[] | null {
  try {
    return JSON.stringify(foldArrays(JSON.parse(body)), null, 2).split('\n');
  } catch {
    return null;
  }
}

type Body = { kind: 'lines'; lines: string[] } | { kind: 'raw'; text: string } | { kind: 'note'; text: string };

function bodyOf(r: ExportedResponse): Body {
  if (!isText(r.contentType)) {
    return { kind: 'note', text: `Not text: ${r.contentType}, ${r.bodyBytes.toLocaleString('en-US')} bytes` };
  }
  const body = r.body ?? '';
  if (r.isBodyCut) {
    return { kind: 'raw', text: body };
  }
  const lines = jsonLines(body);
  return lines ? { kind: 'lines', lines } : { kind: 'raw', text: body };
}

const span = (cls: string, html: string) => `<span class="${cls}">${html}</span>`;
const changedSpan = (cls: string, html: string) => `<span class="${cls} hl" data-testid="changed">${html}</span>`;

function column(r: ExportedResponse, label: string, testId: string, other: ExportedResponse | null): string {
  const headerLines = r.headers.map((h) => `${h.name}: ${h.value}`);
  const headerMarks = other
    ? markChanged(headerLines, other.headers.map((h) => `${h.name}: ${h.value}`))
    : headerLines.map(() => false);
  const headers = headerLines.map((l, i) => (headerMarks[i] ? changedSpan('ln hd', escapeHtml(l)) : span('ln hd', escapeHtml(l)))).join('');

  const body = bodyOf(r);
  let bodyHtml = '';
  if (body.kind === 'note') {
    bodyHtml = `<div class="note">${escapeHtml(body.text)}</div>`;
  } else if (body.kind === 'raw') {
    bodyHtml = (r.isBodyCut ? `<div class="note">${CUT_NOTE}</div>` : '') + `<pre>${escapeHtml(body.text)}</pre>`;
  } else {
    const oldLines = other ? bodyOf(other) : null;
    const marks = oldLines
      ? markChanged(body.lines, oldLines.kind === 'lines' ? oldLines.lines : [])
      : (() => {
          const shown = r.shownPaths;
          return linePaths(body.lines).map((p) => p !== null && shown.some((s) => p === s || p.startsWith(`${s}.`)));
        })();
    bodyHtml = `<pre>${body.lines.map((l, i) => (marks[i] ? changedSpan('ln', highlightJson(l)) : span('ln', highlightJson(l) || '&nbsp;'))).join('')}</pre>`;
  }
  return `<div class="col" data-testid="${testId}"><div class="lab">${escapeHtml(label)}</div>${statusLine(r)}<pre>${headers}</pre>${bodyHtml}</div>`;
}

/** The request client page: one response, or the old and new responses side by side. */
export function requestViewHtml(request: ExportedRequest, opts: { compare: boolean; theme: Theme }): string {
  const compare = opts.compare && request.previous !== null;
  const cols = compare
    ? column(request.previous!, `Old · ${request.previous!.codeLabel}`, 'before', null) +
      column(request.newest, `New · ${request.newest.codeLabel}`, 'after', request.previous)
    : column(request.newest, request.newest.codeLabel, 'after', null);
  const params = request.parameters.filter((p) => p.isOn).map((p) => `${p.name}=${p.value}`).join('&');
  const url = escapeHtml(request.path + (params ? `?${params}` : ''));
  const key = request.keyLabel ? `<span class="key">Key: ${escapeHtml(request.keyLabel)}</span>` : '';
  const body = `<div class="app"><div class="name">${escapeHtml(request.name)}</div>
<div class="line"><span class="m">${escapeHtml(request.method)}</span><span>${url}</span>${key}</div>
<div class="stage"${compare ? ' data-testid="compare"' : ''}>${cols}</div>
<div class="spacer" data-testid="caption-space"></div>
${compare ? `<div class="foot">${FOOTER}</div>` : ''}</div>`;
  return frameHtml({ title: request.name, theme: opts.theme, body, css: CSS });
}
