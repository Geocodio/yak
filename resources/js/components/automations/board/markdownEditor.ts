import { markdown } from '@codemirror/lang-markdown';
import { HighlightStyle, syntaxHighlighting } from '@codemirror/language';
import { Compartment, EditorState, type Extension } from '@codemirror/state';
import { EditorView } from '@codemirror/view';
import { tags } from '@lezer/highlight';

/** The memory file in the editor of AGENTS.md, with markdown highlighting in the colours of the theme. */
const markdownColours = syntaxHighlighting(
    HighlightStyle.define([
        { tag: [tags.heading, tags.heading1, tags.heading2, tags.heading3], color: 'var(--accent-text)', fontWeight: '650' },
        { tag: [tags.list, tags.quote, tags.processingInstruction, tags.contentSeparator], color: 'var(--text-3)' },
        { tag: tags.monospace, color: 'var(--merged)' },
        { tag: tags.strong, fontWeight: '650', color: 'var(--text)' },
        { tag: tags.emphasis, fontStyle: 'italic' },
        { tag: [tags.link, tags.url], color: 'var(--info)' },
    ]),
);

/** Holds the read-only state, so the editor can lock and unlock while it stays open. */
export const lockCompartment = new Compartment();

export const lockExtension = (isLocked: boolean): Extension => [EditorState.readOnly.of(isLocked), EditorView.editable.of(!isLocked)];

export const memoryExtensions = (isLocked: boolean): Extension[] => [markdown(), markdownColours, lockCompartment.of(lockExtension(isLocked))];
