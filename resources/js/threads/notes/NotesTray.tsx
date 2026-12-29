import { Button, IconButton, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ArrowUp, ArrowUpRight, Check, ChevronUp, LoaderCircle, Minus, Paperclip, Pencil, Square, Trash2, X } from 'lucide-react';
import { useEffect, useId, useRef, useState, type CSSProperties, type MouseEvent } from 'react';
import { stop } from '@/routes/threads';
import type { ThreadNote } from '@/types/thread-notes';
import { useLiveSnapshot } from '@/threads/presence/useLiveLayer';
import { NoteEditor } from './NoteEditor';
import { groupByPlace, pinnedTo } from './notePlaces';
import { useNotesHere } from './notesHere';
import { notesCountLabel, trayState, trayWhere } from './trayState';
import type { ThreadNotesHandle } from './useThreadNotes';

/** How many minis the tray draws before it counts the rest. */
const MINIS_SHOWN = 5;

/** How long the list takes to fold away, and a removed row to fold shut; matches `notes-list-close` and `notes-row-fold`. */
const CLOSE_MILLISECONDS = 140;
const FOLD_MILLISECONDS = 180;

/** How long the tray says a set is done, and how long it takes to leave after that; matches `notes-tray-leave`. */
const DONE_MILLISECONDS = 4000;
const LEAVE_MILLISECONDS = 260;
const IDLE_CHECK_MILLISECONDS = 100;

/** Rows after this many arrive together instead of one by one. */
const STAGGERED_ROWS = 8;

/** Whether someone points at the tray or has it focused with the keyboard. A touch screen keeps `:hover` after a tap, so it does not count there. */
function isInUse(tray: HTMLElement | null): boolean {
    return tray !== null && ((window.matchMedia('(hover: hover)').matches && tray.matches(':hover')) || tray.querySelector(':focus-visible') !== null);
}

function NoteMini({ note, isLayerOn, className, style }: { note: ThreadNote; isLayerOn: boolean; className?: string; style?: CSSProperties }) {
    return (
        <span className={cn('note-mini', className)} style={style} data-testid="note-mini" data-done={note.state === 'done'} data-person-colour={isLayerOn ? (note.author?.colour ?? undefined) : undefined}>
            {note.state === 'done' ? note.outcome === 'not_done' ? <Minus size={10} aria-label="Not done" /> : <Check size={10} aria-label="Done" /> : note.number}
        </span>
    );
}

function Minis({ notes, isLayerOn }: { notes: ThreadNote[]; isLayerOn: boolean }) {
    return (
        <span className="inline-flex items-center gap-[3px]">
            {notes.slice(0, MINIS_SHOWN).map((note, index) => (
                <NoteMini key={note.id} note={note} isLayerOn={isLayerOn} className="notes-tray-mini" style={{ animationDelay: `${index * 60}ms` }} />
            ))}
            {notes.length > MINIS_SHOWN && <span className="text-[11px] text-muted">+{notes.length - MINIS_SHOWN}</span>}
        </span>
    );
}

type RowProps = {
    note: ThreadNote;
    index: number;
    isLayerOn: boolean;
    canChange: boolean;
    isEditing: boolean;
    isFolding: boolean;
    onShow?: () => void;
    onEdit: () => void;
    onSave: (body: string) => Promise<void>;
    onCancel: () => void;
    onRemove: () => void;
};

/** One note of the list: a click shows it where it was left; its author can edit or remove it until it is sent. */
function NoteRow({ note, index, isLayerOn, canChange, isEditing, isFolding, onShow, onEdit, onSave, onCancel, onRemove }: RowProps) {
    const style = { animationDelay: `${Math.min(index, STAGGERED_ROWS) * 30}ms` };

    if (isEditing) {
        return (
            <li className="notes-row flex gap-2.5 rounded-[8px] p-2" style={style} data-testid="notes-list-row" data-note-number={note.number} data-editing>
                <NoteMini note={note} isLayerOn={isLayerOn} className="mt-0.5" />
                <NoteEditor label={pinnedTo(note)} initialBody={note.body} saveLabel="Save" onSave={onSave} onCancel={onCancel} className="w-auto min-w-0 flex-1" />
            </li>
        );
    }

    return (
        <li className="notes-row flex items-center gap-0.5 rounded-[8px] hover:bg-panel-2/60" style={style} data-testid="notes-list-row" data-note-number={note.number} data-folding={isFolding || undefined}>
            <button type="button" className="notes-row-main flex min-w-0 flex-1 cursor-pointer items-start gap-2.5 rounded-[8px] p-2 text-left focus-visible:outline-offset-0 focus-visible:outline-accent/40 disabled:cursor-default" onClick={onShow} disabled={onShow === undefined} data-testid="notes-list-show">
                <NoteMini note={note} isLayerOn={isLayerOn} className="mt-px" />
                <span className="flex min-w-0 flex-1 flex-col gap-px text-[13px] leading-[1.45]">
                    <span className="line-clamp-3 whitespace-pre-wrap break-words text-body">
                        {isLayerOn && note.author !== null && <b className="mr-1.5 text-[12px] font-semibold">{note.author.firstName}</b>}
                        {note.body}
                    </span>
                    <span className="flex items-center gap-1 text-[12px] text-muted">
                        <span className="truncate">{pinnedTo(note)}</span>
                        {note.attachments.length > 0 && (
                            <span className="inline-flex shrink-0 items-center gap-0.5" title={note.attachments.map((attachment) => attachment.name).join(', ')} data-testid="notes-list-files">
                                <Paperclip size={12} aria-hidden />
                                {note.attachments.length}
                            </span>
                        )}
                        {onShow !== undefined && <ArrowUpRight size={12} className="notes-row-go shrink-0" aria-hidden />}
                    </span>
                    {note.state === 'done' && note.outcomeSummary !== null && note.outcomeSummary !== '' && (
                        <span className="mt-1 rounded-[6px] bg-panel-2 px-2 py-1 text-[12px] text-body" data-testid="notes-list-outcome">
                            {note.outcomeSummary}
                        </span>
                    )}
                </span>
            </button>
            {canChange && note.canEdit && (
                <span className="notes-row-actions flex shrink-0 gap-0.5 pr-1.5">
                    <button type="button" className="notes-row-icon" onClick={onEdit} aria-label={`Edit note ${note.number}`} title="Edit" data-testid="notes-list-edit">
                        <Pencil size={14} aria-hidden />
                    </button>
                    <button type="button" className="notes-row-icon hover:text-fail" onClick={onRemove} aria-label={`Remove note ${note.number}`} title="Remove" data-testid="notes-list-remove">
                        <Trash2 size={14} aria-hidden />
                    </button>
                </span>
            )}
        </li>
    );
}

type Props = {
    threadId: string;
    notes: ThreadNotesHandle;
    runningSendKey: string | null;
    isLayerOn: boolean;
    /** Opens the place a note was left and its pin there. */
    onShowNote?: (number: number) => void;
    onStop?: () => void;
};

/**
 * The pill at the foot of the dock that collects notes, sends them as one request and follows them until Yak answers.
 * A click on it opens the list of its notes, grouped by the place each was left, the place on screen first.
 */
export function NotesTray({ threadId, notes, runningSendKey, isLayerOn, onShowNote, onStop }: Props) {
    const [isSending, setIsSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [isClosing, setIsClosing] = useState(false);
    const [editingId, setEditingId] = useState<number | null>(null);
    const [foldingId, setFoldingId] = useState<number | null>(null);
    const [isLeaving, setIsLeaving] = useState(false);
    const root = useRef<HTMLDivElement>(null);
    const timers = useRef<ReturnType<typeof setTimeout>[]>([]);
    const closeTimer = useRef<ReturnType<typeof setTimeout> | undefined>(undefined);
    const isOpenedByPointer = useRef(false);
    const listId = useId();
    const hereKey = useNotesHere();
    const tray = trayState(notes.notes, notes.waitingSendKeys, runningSendKey, notes.answeredSendKey);
    const lastRemoved = notes.removed.at(-1) ?? null;
    const live = useLiveSnapshot();
    const writingCount = isLayerOn && live.threadId === threadId ? Object.keys(live.state.drafts).length : 0;
    const canChange = tray.state === 'notes' && !isSending;

    const later = (callback: () => void, milliseconds: number): void => {
        timers.current.push(setTimeout(callback, milliseconds));
    };

    useEffect(
        () => () => {
            timers.current.forEach(clearTimeout);
            clearTimeout(closeTimer.current);
        },
        [],
    );

    const close = (): void => {
        if (!isOpen || isClosing) {
            return;
        }

        setIsClosing(true);
        closeTimer.current = setTimeout(() => {
            setIsOpen(false);
            setIsClosing(false);
            setEditingId(null);
        }, CLOSE_MILLISECONDS);
    };

    // A press outside the tray closes the list, and so does Esc wherever the focus is, unless a note is being edited.
    useEffect(() => {
        if (!isOpen) {
            return;
        }

        const onPointerDown = (event: PointerEvent): void => {
            if (root.current !== null && !root.current.contains(event.target as Node)) {
                close();
            }
        };
        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Escape' && editingId === null) {
                close();

                // Esc turns a mouse click's focus into keyboard focus, which would keep an answered set on screen.
                if (tray.state === 'done' && isOpenedByPointer.current && document.activeElement instanceof HTMLElement && root.current?.contains(document.activeElement)) {
                    document.activeElement.blur();
                }
            }
        };
        // A press inside a frame, such as the preview of the running app, reaches only the frame: the page sees its focus leave.
        const onBlur = (): void => {
            if (document.activeElement instanceof HTMLIFrameElement) {
                close();
            }
        };
        document.addEventListener('pointerdown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        window.addEventListener('blur', onBlur);

        return () => {
            document.removeEventListener('pointerdown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
            window.removeEventListener('blur', onBlur);
        };
    });

    const isUndoOnly = tray.state !== 'notes' && lastRemoved !== null;

    // A tray without its list (empty, or showing only Undo) forgets that the list was open, so it does not open again by itself.
    const isListGone = tray.notes.length === 0 || isUndoOnly;
    useEffect(() => {
        if (isListGone) {
            clearTimeout(closeTimer.current);
            setIsOpen(false);
            setIsClosing(false);
            setEditingId(null);
        }
    }, [isListGone]);

    // An answered set says so for a moment and leaves, but never while someone points at it, has it focused or reads its list.
    // It asks the page each time: a button or row that goes away under the pointer or with the focus sends no leave event.
    const isDoneClosed = tray.state === 'done' && !isUndoOnly && !isOpen;
    const { answeredSendKey, forgetAnswered } = notes;
    useEffect(() => {
        if (!isDoneClosed) {
            return;
        }

        let idleMilliseconds = 0;
        const timer = setInterval(() => {
            idleMilliseconds = isInUse(root.current) ? 0 : idleMilliseconds + IDLE_CHECK_MILLISECONDS;
            setIsLeaving(idleMilliseconds >= DONE_MILLISECONDS);

            if (idleMilliseconds >= DONE_MILLISECONDS + LEAVE_MILLISECONDS) {
                forgetAnswered();
            }
        }, IDLE_CHECK_MILLISECONDS);

        return () => {
            clearInterval(timer);
            setIsLeaving(false);
        };
    }, [isDoneClosed, answeredSendKey, forgetAnswered]);

    if (tray.state === 'none' && !isUndoOnly) {
        return null;
    }

    const send = async (): Promise<void> => {
        close();
        setIsSending(true);
        setError(null);

        try {
            await notes.send(crypto.randomUUID());
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'The notes were not sent. Try again.');
        } finally {
            setIsSending(false);
        }
    };

    const show = (note: ThreadNote): void => {
        close();
        onShowNote?.(note.number);
    };

    const remove = (note: ThreadNote): void => {
        setFoldingId(note.id);
        later(() => {
            setFoldingId(null);
            notes.removeWithUndo(note.id);
        }, FOLD_MILLISECONDS);
    };

    // A click while the list folds away opens it again.
    const toggle = (event: MouseEvent<HTMLButtonElement>): void => {
        if (isOpen && !isClosing) {
            close();
        } else {
            clearTimeout(closeTimer.current);
            // A click made with Enter or Space has no click count.
            isOpenedByPointer.current = event.detail > 0;
            setIsClosing(false);
            setIsOpen(true);
        }
    };

    const isListShown = isOpen && tray.notes.length > 0 && !isUndoOnly;
    const toggleProps = { type: 'button' as const, onClick: toggle, 'aria-expanded': isListShown && !isClosing, 'aria-controls': listId, 'data-testid': 'notes-tray-toggle', className: cn('notes-tray-toggle flex h-8 min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-[7px] px-1.5 text-left hover:bg-panel-2', isListShown && 'bg-panel-2') };
    const chevron = <ChevronUp size={13} className="notes-tray-chevron ml-auto shrink-0 text-muted" aria-hidden />;
    let index = 0;

    return (
        // Files and Preview both end in a bar, so the tray floats above it.
        <div
            ref={root}
            className="absolute bottom-[66px] left-1/2 z-30 flex w-max max-w-[calc(100%-24px)] -translate-x-1/2 flex-col items-center gap-2 max-sm:w-[calc(100%-24px)]"
        >
            {isListShown && (
                <div id={listId} role="region" aria-label="Notes for Yak" className="notes-list w-0 min-w-full overflow-y-auto overscroll-contain rounded-[12px] border border-hair bg-panel p-1 shadow-overlay" style={{ maxHeight: 'min(60vh, 440px)' }} data-closing={isClosing || undefined} data-testid="notes-list">
                    {lastRemoved !== null && tray.state === 'notes' && (
                        <div className="notes-swap mb-0.5 flex items-center justify-between rounded-[8px] bg-panel-2 py-1 pl-3 pr-1 text-[12.5px] text-muted" data-testid="notes-list-undo">
                            <span>Note {lastRemoved.number} removed</span>
                            <Button variant="tertiary" className="h-7 px-2.5 text-accent-text" onClick={() => notes.undoRemove(lastRemoved.id)} data-testid="notes-undo">
                                Undo
                            </Button>
                        </div>
                    )}
                    {groupByPlace(tray.notes, hereKey).map((group) => (
                        <section key={group.place.key} aria-label={group.isHere ? group.place.hereLabel : group.place.heading} data-testid="notes-list-group" data-here={group.isHere || undefined}>
                            <h3 className="flex gap-1.5 px-2.5 pb-0.5 pt-2 text-[11.5px] font-medium text-muted">
                                <span>{group.isHere ? group.place.hereLabel : group.place.heading}</span>
                                {group.isHere && <span className="truncate font-normal text-faint">{group.place.label}</span>}
                            </h3>
                            <ul>
                                {group.notes.map((note) => (
                                    <NoteRow
                                        key={note.id}
                                        note={note}
                                        index={index++}
                                        isLayerOn={isLayerOn}
                                        canChange={canChange}
                                        isEditing={editingId === note.id}
                                        isFolding={foldingId === note.id}
                                        onShow={onShowNote === undefined ? undefined : () => show(note)}
                                        onEdit={() => setEditingId(note.id)}
                                        onSave={async (body) => {
                                            await notes.update(note.id, body);
                                            setEditingId(null);
                                        }}
                                        onCancel={() => setEditingId(null)}
                                        onRemove={() => remove(note)}
                                    />
                                ))}
                            </ul>
                        </section>
                    ))}
                </div>
            )}
            {error !== null && tray.state === 'notes' && (
                <p className="notes-shake rounded-control border border-hair bg-panel px-2.5 py-1 text-[12px] text-fail shadow-overlay" role="alert" data-testid="notes-tray-error">
                    {error}
                </p>
            )}
            <div className="notes-tray flex h-11 w-full min-w-0 items-center gap-1.5 whitespace-nowrap rounded-[10px] border border-hair bg-panel px-1.5 text-[12.5px] text-body shadow-overlay sm:min-w-[440px]" data-testid="notes-tray" data-tray-state={isUndoOnly ? 'removed' : tray.state} data-leaving={isLeaving || undefined}>
                {isUndoOnly && lastRemoved !== null && (
                    <>
                        <span className="notes-swap flex-1 px-2 text-muted">Note {lastRemoved.number} removed</span>
                        <Button variant="tertiary" className="h-[30px] text-accent-text" onClick={() => notes.undoRemove(lastRemoved.id)} data-testid="notes-undo">
                            Undo
                        </Button>
                    </>
                )}
                {!isUndoOnly && tray.state === 'notes' && (
                    <>
                        <button {...toggleProps}>
                            <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                            {writingCount === 0 ? (
                                <>
                                    <span className="notes-swap">
                                        <b className="font-semibold">{tray.count}</b> {tray.count === 1 ? 'note' : 'notes'} for Yak
                                    </span>
                                    <span className="notes-swap min-w-0 truncate text-muted max-sm:hidden">{trayWhere(tray.notes, hereKey)}</span>
                                </>
                            ) : (
                                <span className="notes-swap" data-testid="notes-tray-writing">
                                    <b className="font-semibold">{tray.count} ready</b>, {writingCount} still being written
                                </span>
                            )}
                            {chevron}
                        </button>
                        <Button variant="primary" className="h-[30px] shrink-0" icon={<ArrowUp size={13} />} pending={isSending} onClick={() => void send()} data-testid="notes-tray-send">
                            {isSending ? 'Sending' : error === null ? 'Send to Yak' : 'Try again'}
                        </Button>
                    </>
                )}
                {!isUndoOnly && tray.state === 'waiting' && (
                    <button {...toggleProps}>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        <span className="notes-swap">
                            <b className="font-semibold">{tray.count}</b> {tray.count === 1 ? 'note waits' : 'notes wait'} in the queue
                        </span>
                        {chevron}
                    </button>
                )}
                {!isUndoOnly && tray.state === 'working' && (
                    <>
                        <button {...toggleProps}>
                            <LoaderCircle size={14} className="activity-spin shrink-0 text-muted" aria-hidden />
                            <span className="notes-swap">
                                Yak is working on <b className="font-semibold">{notesCountLabel(tray.count)}</b>
                            </span>
                            <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                            {chevron}
                        </button>
                        <Button variant="secondary" className="h-[30px] shrink-0" icon={<Square size={11} />} onClick={onStop ?? (() => router.post(stop.url(threadId), {}, { preserveScroll: true }))} data-testid="notes-tray-stop">
                            Stop
                        </Button>
                    </>
                )}
                {!isUndoOnly && tray.state === 'done' && (
                    <button {...toggleProps}>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        <span className="notes-swap">
                            <b className="font-semibold">{notesCountLabel(tray.count)}</b> done
                        </span>
                        {chevron}
                    </button>
                )}
            </div>
        </div>
    );
}

const HINT_DISMISSED_KEY = 'yak.notes-hint.dismissed';

function readHintDismissed(): boolean {
    try {
        return window.localStorage.getItem(HINT_DISMISSED_KEY) === '1';
    } catch {
        return false;
    }
}

/** The pill that says how to leave a note while the tray has nothing to show. Once dismissed, the idle one never comes back in this browser. */
export function NotesHint({ kind, label = 'Add note' }: { kind: 'idle' | 'mode'; /** The words on the button that turns note mode on. */ label?: string }) {
    const [isDismissed, setIsDismissed] = useState(readHintDismissed);

    if (kind === 'idle' && isDismissed) {
        return null;
    }

    const dismiss = () => {
        setIsDismissed(true);

        try {
            window.localStorage.setItem(HINT_DISMISSED_KEY, '1');
        } catch {
            // Without storage the hint stays away until the view opens again.
        }
    };

    return (
        <div className="pointer-events-none absolute bottom-[50px] left-1/2 z-30 flex -translate-x-1/2 justify-center max-sm:w-[calc(100vw-24px)]">
            <div className={cn('flex items-center gap-1 rounded-[10px] border border-hair bg-panel py-2.5 pl-3.5 text-[12.5px] text-muted shadow-overlay', kind === 'idle' ? 'pr-2' : 'pr-3.5')} data-testid="notes-hint" data-hint={kind}>
                <p>{kind === 'idle' ? `Turn on ${label} or press N, then click anything to leave a note for Yak` : 'Click anything to pin a note. Esc cancels.'}</p>
                {kind === 'idle' && (
                    <IconButton label="Dismiss" onClick={dismiss} className="pointer-events-auto -my-1.5 shrink-0" data-testid="notes-hint-dismiss">
                        <X size={14} aria-hidden="true" />
                    </IconButton>
                )}
            </div>
        </div>
    );
}
