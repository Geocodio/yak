import { Check, Image, MapPin, Minus } from 'lucide-react';
import { isAppNote } from '@/types/thread-notes';
import type { ThreadNote, ThreadNoteSet } from '@/types/thread-notes';

type Props = {
    noteSet: ThreadNoteSet;
    /** The stored notes, which know how each one ended; empty where the page has no notes route. */
    notes: ThreadNote[];
    isLayerOn: boolean;
    /** Jumps to the note's lines; absent where the page cannot (the phone's embedded conversation). */
    onShowPin?: (number: number) => void;
};

/** The notes a request carried, each with its place, and how Claude answered it. */
export function NoteSetCard({ noteSet, notes, isLayerOn, onShowPin }: Props) {
    const count = noteSet.notes.length;

    return (
        <div className="mt-1 flex flex-col gap-0.5 rounded-card border border-hair bg-panel-2/40 px-3 py-2" data-testid="note-set-card">
            <p className="flex items-center gap-1.5 text-[12px] font-medium text-body">
                <MapPin size={12} className="text-muted" aria-hidden />
                {count} {count === 1 ? 'note' : 'notes'} for Claude
            </p>
            {noteSet.notes.map((item) => {
                const stored = notes.find((note) => note.id === item.id);
                const isDone = stored?.state === 'done';
                const outcome = isDone ? (stored.outcome === 'not_done' ? 'not_done' : 'done') : null;
                const colour = isLayerOn ? (item.author?.colour ?? undefined) : undefined;

                return (
                    <div key={item.id} className="group flex items-start gap-2.5 py-1.5" data-testid="note-set-row" data-note-number={item.number}>
                        <span className="note-mini mt-0.5" data-testid="note-mini" data-done={isDone} data-person-colour={colour}>
                            {outcome === 'done' ? <Check size={10} aria-hidden /> : outcome === 'not_done' ? <Minus size={10} aria-hidden /> : item.number}
                        </span>
                        <div className="min-w-0 flex-1 text-[13px] leading-[1.45]">
                            {isLayerOn && item.author !== null && <b className="mr-1.5 text-[12px] font-semibold text-body">{item.author.firstName}</b>}
                            <span className="break-words text-body">{item.body}</span>
                            <span className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[12px] text-muted">
                                <span>
                                    {item.where}
                                    {item.quote !== '' && ' · '}
                                </span>
                                {item.quote !== '' && <code className="max-w-full truncate rounded bg-panel-2 px-1 font-mono text-[11.5px]">{item.quote}</code>}
                                {onShowPin !== undefined && stored !== undefined && (
                                    <button type="button" onClick={() => onShowPin(item.number)} className="inline-flex cursor-pointer items-center gap-1 text-accent-text opacity-0 transition-opacity group-focus-within:opacity-100 group-hover:opacity-100 focus-visible:opacity-100 max-sm:opacity-100" data-testid="note-set-show-pin">
                                        <MapPin size={11} aria-hidden />
                                        Show pin
                                    </button>
                                )}
                                {stored !== undefined && isAppNote(stored) && stored.anchor.screenshotUrl !== null && (
                                    <a href={stored.anchor.screenshotUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-accent-text hover:underline" data-testid="note-set-screenshot">
                                        <Image size={11} aria-hidden />
                                        Screenshot
                                    </a>
                                )}
                            </span>
                            {stored?.outcome === 'not_done' && stored.outcomeSummary !== null && stored.outcomeSummary !== '' && <span className="mt-0.5 block text-[12px] text-muted">Not done: {stored.outcomeSummary}</span>}
                        </div>
                    </div>
                );
            })}
        </div>
    );
}
