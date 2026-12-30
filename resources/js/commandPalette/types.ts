import type { ThreadLineRow } from '../components/shell/threadLine.ts';
import type { PaletteSearchDoc, PaletteSearchThread } from '../types/paletteSearch.ts';
import type { ShortcutId } from './shortcuts.ts';

export type PaletteStep = {
    title: string;
    placeholder: string;
    items: (query: string) => PaletteAction[] | Promise<PaletteAction[]>;
};

export type ThreadResult = PaletteSearchThread & { listRow: ThreadLineRow };

export type PaletteAction = {
    id: string;
    label: string;
    /** Extra match words, never shown. */
    keywords: string[];
    /** Trailing muted text, for example "new window". */
    hint?: string;
    /** A docs result: its row shows the section and the text that matched. */
    doc?: PaletteSearchDoc;
    /** Key into the shortcut table. */
    shortcut?: ShortcutId;
    /** A second key for the same action, which the palette does not show. */
    otherShortcut?: ShortcutId;
    /** Makes the row a link; Cmd-click opens a new tab. With `run`, a plain click runs that instead. */
    href?: string;
    destructive?: boolean;
    confirm?: { title: string; body: string; confirmLabel: string };
    /** Reason the action cannot run now. */
    unavailable?: string;
    run?: () => void;
    /** In place of `run`. */
    steps?: PaletteStep;
    /** The thread of a search result; its row shows where the thread stands. */
    thread?: ThreadResult;
    /** Child actions of a search result. */
    more?: PaletteStep;
};

export type ActionGroup = { group: string; actions: PaletteAction[] };
