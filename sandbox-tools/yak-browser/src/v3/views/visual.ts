import { readFileSync } from 'node:fs';
import { frameHtml, type Theme } from './frame.ts';

export const MAX_STEPS = 12;

const steps = Array.from({ length: MAX_STEPS }, (_, i) => i + 1);
const REVEAL_RULES = steps
  .map((n) => `${steps.slice(0, n).map((k) => `[data-revealed="${n}"] [data-step="${k}"]`).join(',')}{opacity:1}`)
  .join('');
const CSS = `.visual{min-height:100vh;display:flex;align-items:center;justify-content:center;padding:32px}.visual svg{max-width:100%;height:auto}[data-step]{opacity:0;transition:opacity 600ms ease}${REVEAL_RULES}`;

/** Why a drawing is not self-contained, or null. Shared by the lint and the view. */
export function visualProblem(html: string): string | null {
  if (/<script|<iframe|<foreignObject|@import/i.test(html)) return 'no script, iframe, foreignObject or @import';
  if (/\son\w+\s*=/i.test(html)) return 'no event handler attributes';
  if (/url\(\s*(?!["']?(?:#|data:))/i.test(html)) return 'url() may only point to #id or data:';
  if (/\b(?:src|href)\s*=\s*(?!["']?(?:#|data:))/i.test(html)) return 'src and href may only be #id or data:';
  return null;
}

/** The agent's drawing (scripts and external references were already refused by the lint) in the frame. Elements with data-step stay hidden until `step` reveals them. */
export function visualViewHtml(file: string, theme: Theme): string {
  const html = readFileSync(file, 'utf8');
  const problem = visualProblem(html);
  if (problem) throw new Error(`${file} must be self-contained: ${problem}`);
  return frameHtml({ title: 'Diagram', theme, css: CSS, body: `<div class="visual" data-testid="visual">${html}</div>` });
}
