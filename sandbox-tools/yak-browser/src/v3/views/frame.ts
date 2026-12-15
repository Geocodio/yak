/** Mirrors the colour and font fields of video/src/lib/v3/types.ts Theme (duplicated on purpose, no shared package). */
export type Theme = {
  colors: { background: string; surface: string; ink: string; muted: string; accent: string; done: string };
  fonts: { display: string; body: string; mono: string };
};

/** Copy of the renderer's DEFAULT_THEME (video/src/lib/v3/theme.ts). */
export const DEFAULT_THEME: Theme = {
  colors: { background: '#f5f0e8', surface: '#3d4f5f', ink: '#1f2428', muted: '#4e5049', accent: '#c4744a', done: '#7a8c5e' },
  fonts: { display: 'Bricolage Grotesque', body: 'Instrument Sans', mono: 'JetBrains Mono' },
};

export function escapeHtml(text: string): string {
  return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

const stack = (name: string, fallback: string) => `'${name.replace(/['\\]/g, '')}', ${fallback}`;

/** A complete page. Fonts resolve from the system or the image only: no network, so no @import. */
export function frameHtml(opts: { title: string; theme: Theme; body: string; css?: string }): string {
  const { colors: c, fonts: f } = opts.theme;
  const vars = [
    `--yak-bg:${c.background}`, `--yak-ink:${c.ink}`, `--yak-muted:${c.muted}`, `--yak-accent:${c.accent}`,
    `--yak-done:${c.done}`, `--yak-surface:${c.surface}`,
    `--yak-font-display:${stack(f.display, 'system-ui, sans-serif')}`,
    `--yak-font-body:${stack(f.body, 'system-ui, sans-serif')}`,
    `--yak-font-mono:${stack(f.mono, "ui-monospace, 'SF Mono', Menlo, monospace")}`,
  ].join(';');
  const base = `:root{${vars}}*{box-sizing:border-box}body{margin:0;background:var(--yak-bg);color:var(--yak-ink);font-family:var(--yak-font-body)}`;
  return `<!doctype html><html lang="en"><head><meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:; font-src data:"><meta charset="utf-8"><title>${escapeHtml(opts.title)}</title><style>${base}${opts.css ?? ''}</style></head><body>${opts.body}</body></html>`;
}
