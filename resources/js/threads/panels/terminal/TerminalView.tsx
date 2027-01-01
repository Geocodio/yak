import { FitAddon } from '@xterm/addon-fit';
import { Terminal, type ITheme } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';
import { useEffect, useRef, type MutableRefObject } from 'react';
import { isDark, onLookChange } from '@/look/lookStore';

export type TerminalControls = {
    clear: () => void;
    focus: () => void;
    isApplicationCursorKeys: () => boolean;
};

type Props = {
    /** Raw bytes the user typed (already text), to send to the shell. */
    onInput: (data: string) => void;
    onResize: (cols: number, rows: number) => void;
    /** Subscribes to bytes from the shell; returns the unsubscribe function. */
    subscribe: (callback: (chunk: Uint8Array) => void) => () => void;
    controls: MutableRefObject<TerminalControls | null>;
    label: string;
    /** Escape and then Tab: the way out for a person who uses only the keyboard, because the shell takes Tab. */
    onLeave?: () => void;
};

/** Tab leaves the terminal when it follows Escape this fast. */
const LEAVE_WITHIN_MS = 1000;

function token(name: string, fallback: string): string {
    return getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;
}

function buildTheme(): ITheme {
    const dark = isDark();

    return {
        background: token('--panel-2', dark ? '#1b1d21' : '#eef0f2'),
        foreground: token('--text', dark ? '#e6e8eb' : '#1d2125'),
        cursor: token('--text', dark ? '#e6e8eb' : '#1d2125'),
        selectionBackground: dark ? 'rgba(127, 156, 180, 0.35)' : 'rgba(74, 101, 128, 0.25)',
        green: dark ? '#7ccf8e' : '#2d7a3e',
        brightBlack: dark ? '#8a9099' : '#6b727b',
    };
}

const codeFont = (): string => token('--font-mono', 'ui-monospace, SFMono-Regular, Menlo, monospace');

/** The xterm.js surface. Lazy-loaded so the xterm bundle stays out of the thread page until the Terminal tab opens. */
export default function TerminalView({ onInput, onResize, subscribe, controls, label, onLeave }: Props) {
    const host = useRef<HTMLDivElement | null>(null);
    const latest = useRef({ onInput, onResize, onLeave });
    latest.current = { onInput, onResize, onLeave };

    useEffect(() => {
        const element = host.current;
        if (element === null) {
            return;
        }

        const terminal = new Terminal({
            scrollback: 5000,
            cursorBlink: true,
            // xterm measures its columns in this font, so a font that is still loading waits behind a generic one.
            fontFamily: document.fonts.check(`13px ${codeFont()}`) ? codeFont() : 'monospace',
            fontSize: 13,
            theme: buildTheme(),
        });
        const fit = new FitAddon();
        terminal.loadAddon(fit);
        terminal.open(element);
        terminal.textarea?.setAttribute('aria-label', label);

        let escapedAt = Number.NEGATIVE_INFINITY;
        terminal.attachCustomKeyEventHandler((event) => {
            if (event.type !== 'keydown' || latest.current.onLeave === undefined) {
                return true;
            }
            if (event.key === 'Tab' && !event.shiftKey && event.timeStamp - escapedAt < LEAVE_WITHIN_MS) {
                event.preventDefault();
                latest.current.onLeave();

                return false;
            }
            escapedAt = event.key === 'Escape' ? event.timeStamp : Number.NEGATIVE_INFINITY;

            return true;
        });

        let debounce: ReturnType<typeof setTimeout> | null = null;
        const refit = () => {
            // A hidden tab or a Terminal view parked outside the dock has no size; fitting it would shrink the shell and reflow its scrollback.
            if (element.clientWidth === 0 || element.clientHeight === 0) {
                return;
            }
            try {
                fit.fit();
            } catch {
                return;
            }
            latest.current.onResize(terminal.cols, terminal.rows);
        };
        refit();

        const observer = new ResizeObserver(() => {
            if (debounce) {
                clearTimeout(debounce);
            }
            debounce = setTimeout(refit, 100);
        });
        observer.observe(element);

        const dataSubscription = terminal.onData((data) => latest.current.onInput(data));
        const unsubscribe = subscribe((chunk) => terminal.write(chunk));
        let isDisposed = false;
        const applyCodeFont = () => {
            const font = codeFont();
            void document.fonts
                .load(`13px ${font}`)
                .catch(() => [])
                .then(() => {
                    if (!isDisposed && terminal.options.fontFamily !== font) {
                        terminal.options.fontFamily = font;
                        refit();
                    }
                });
        };
        applyCodeFont();
        const stopFollowing = onLookChange(() => {
            terminal.options.theme = buildTheme();
            applyCodeFont();
        });

        controls.current = {
            clear: () => terminal.clear(),
            focus: () => terminal.focus(),
            isApplicationCursorKeys: () => terminal.modes.applicationCursorKeysMode,
        };

        return () => {
            controls.current = null;
            isDisposed = true;
            stopFollowing();
            if (debounce) {
                clearTimeout(debounce);
            }
            observer.disconnect();
            unsubscribe();
            dataSubscription.dispose();
            terminal.dispose();
        };
    }, [subscribe, controls, label]);

    return <div ref={host} className="h-full w-full overflow-hidden p-2" data-testid="terminal-view" />;
}
