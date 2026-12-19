import { Check, Image, Minus, Paperclip } from 'lucide-react';
import { useState } from 'react';
import { clockTime } from '@/lib/format';
import { FloatingBox } from './FloatingBox';
import { isAppNote, isCodeNote, type ApiResponseNote, type ThreadNote } from '@/types/thread-notes';
import { NoteEditor } from './NoteEditor';
import { lineLabel } from './noteRanges';

function timeOf(iso: string | null): string {
    return iso === null ? '' : clockTime(iso);
}

/** What Claude did with a note, in the words the pin bubble uses. */
export function outcomeLines(note: ThreadNote): string[] {
    if (note.state !== 'done') {
        return [];
    }
    if (note.outcome === null) {
        return ['Yak did not report on this note'];
    }

    return [`${note.outcome === 'done' ? 'Done' : 'Not done'} by Yak · ${timeOf(note.answeredAt)}`, ...(note.outcomeSummary === null || note.outcomeSummary === '' ? [] : [note.outcomeSummary])];
}

/** The files attached to a note: images as small pictures, other files by name. Each opens in a new tab. */
function NoteFiles({ note }: { note: ThreadNote }) {
    if (note.attachments.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-1.5" data-testid="note-files">
            {note.attachments.map((attachment) =>
                attachment.isImage ? (
                    <a key={attachment.id} href={attachment.url} target="_blank" rel="noopener noreferrer" title={attachment.name} className="block overflow-hidden rounded-control border border-hair">
                        <img src={attachment.url} alt={attachment.name} className="h-12 max-w-[120px] object-cover" />
                    </a>
                ) : (
                    <a key={attachment.id} href={attachment.downloadUrl} className="inline-flex max-w-full items-center gap-1 text-[12px] text-accent-text hover:underline">
                        <Paperclip size={12} aria-hidden />
                        <span className="truncate">{attachment.name}</span>
                    </a>
                ),
            )}
        </div>
    );
}

type BubbleProps = {
    /** A pin's note: a note on an API response has no pin. */
    note: Exclude<ThreadNote, ApiResponseNote>;
    isLayerOn: boolean;
    onEdit: (body: string) => Promise<void>;
    onRemove: () => Promise<void>;
};

/** The element in words: its text, cut to 40 characters, or its tag when it has none. */
export function elementLabel(anchor: { tag: string; text: string }): string {
    const text = anchor.text.trim();

    return text === '' ? `${anchor.tag} element` : `“${text.length > 40 ? `${text.slice(0, 40)}…` : text}”`;
}

/** The open pin: who and where, the note, how it ended, and Edit and Remove for its author. */
export function NoteBubble({ note, isLayerOn, onEdit, onRemove }: BubbleProps) {
    const [isEditing, setIsEditing] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const lines = outcomeLines(note);
    const place = `Note ${note.number} · ${isCodeNote(note) ? lineLabel(note.anchor.startLine, note.anchor.endLine) : elementLabel(note.anchor)}`;

    if (isEditing) {
        return <NoteEditor label={place} initialBody={note.body} saveLabel="Save" onCancel={() => setIsEditing(false)} onSave={async (body) => { await onEdit(body); setIsEditing(false); }} />;
    }

    return (
        <div className="flex w-[280px] max-w-full flex-col gap-1.5 font-sans text-[12.5px] leading-[1.45] text-body" data-testid="note-pin-bubble">
            <div className="flex flex-wrap items-baseline gap-x-1.5 text-[11.5px] text-muted">
                {isLayerOn && note.author !== null && <b className="font-semibold text-body">{note.author.firstName}</b>}
                <span>{place}</span>
                {note.state === 'outdated' && <span className="rounded-pill bg-panel-2 px-1.5 py-px text-[11px] font-medium text-muted">Outdated</span>}
            </div>
            <p className="whitespace-pre-wrap break-words">{note.body}</p>
            <NoteFiles note={note} />
            {note.state === 'outdated' && (
                <>
                    <p className="text-muted">{isCodeNote(note) ? 'The lines changed. This note keeps a copy of what it pointed at.' : 'The element is gone from the latest version. This note keeps a copy of what it pointed at.'}</p>
                    <pre className="max-h-32 overflow-auto rounded-control bg-panel-2 p-2 font-mono text-[11.5px]">
                        <code>{isCodeNote(note) ? note.anchor.lines.join('\n') : note.anchor.text}</code>
                    </pre>
                </>
            )}
            {isAppNote(note) && note.anchor.screenshotUrl !== null && (
                <a href={note.anchor.screenshotUrl} target="_blank" rel="noopener noreferrer" className="inline-flex w-fit items-center gap-1 text-[12px] text-accent-text hover:underline" data-testid="note-pin-screenshot">
                    <Image size={12} aria-hidden />
                    Screenshot
                </a>
            )}
            {lines.map((line, index) => (
                <p key={index} className={index === 0 ? 'font-medium' : 'text-muted'}>
                    {line}
                </p>
            ))}
            {error !== null && (
                <p className="text-[12px] text-fail" role="alert">
                    {error}
                </p>
            )}
            {note.canEdit && (
                <div className="flex gap-3 text-[12px]">
                    <button type="button" className="cursor-pointer text-accent-text hover:underline" onClick={() => setIsEditing(true)} data-testid="note-pin-edit">
                        Edit
                    </button>
                    <button type="button" className="cursor-pointer text-muted hover:text-fail" onClick={() => onRemove().catch((failure: unknown) => setError(failure instanceof Error ? failure.message : 'The note was not removed.'))} data-testid="note-pin-remove">
                        Remove
                    </button>
                </div>
            )}
        </div>
    );
}

type Props = BubbleProps & {
    isOpen: boolean;
    onToggle: () => void;
};

/** The dot a note leaves on its lines: its number while waiting, a check or a dash once answered; the bubble opens on a click. */
export function NotePin({ note, isOpen, onToggle, isLayerOn, onEdit, onRemove }: Props) {
    const [button, setButton] = useState<HTMLButtonElement | null>(null);
    const outcome = note.state === 'done' ? (note.outcome === 'not_done' ? 'not_done' : 'done') : null;

    return (
        <span className="inline-flex" data-testid="note-pin-wrap">
            <button
                ref={setButton}
                type="button"
                className="note-pin"
                onClick={onToggle}
                aria-expanded={isOpen}
                aria-label={`Note ${note.number}`}
                data-testid="note-pin"
                data-note-number={note.number}
                data-note-state={note.state}
                data-person-colour={isLayerOn ? (note.author?.colour ?? undefined) : undefined}
            >
                {outcome === 'done' ? <Check size={12} aria-hidden /> : outcome === 'not_done' ? <Minus size={12} aria-hidden /> : note.number}
            </button>
            {isOpen && (
                <FloatingBox anchor={button} onDismiss={onToggle}>
                    <NoteBubble note={note} isLayerOn={isLayerOn} onEdit={onEdit} onRemove={onRemove} />
                </FloatingBox>
            )}
        </span>
    );
}
