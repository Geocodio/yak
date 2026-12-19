const SYMBOLS: Record<string, string> = {
  Meta: '⌘',
  Control: 'Ctrl',
  Alt: '⌥',
  Shift: '⇧',
  Enter: '↵',
  Escape: 'Esc',
  Backspace: '⌫',
  Delete: 'Del',
  Tab: 'Tab',
  ArrowUp: '↑',
  ArrowDown: '↓',
  ArrowLeft: '←',
  ArrowRight: '→',
  Space: 'Space',
  ' ': 'Space',
  ControlOrMeta: '⌘',
};

/** The keycaps for a Playwright key like `Meta+K` or `Enter`: `['⌘', 'K']`, `['↵']`. */
export function keycaps(press: string): string[] {
  return press
    .split('+')
    .filter((part) => part.length > 0)
    .map((part) => SYMBOLS[part] ?? (part.length === 1 ? part.toUpperCase() : part.replace(/^Key(?=[A-Z]$)|^Digit(?=\d$)/, '')));
}
