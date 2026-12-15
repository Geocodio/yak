import { Button } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ArrowUp, Check, LoaderCircle, Minus, Square } from 'lucide-react';
import { useState } from 'react';
import { stop } from '@/routes/threads';
import { isApiResponseNote, type ThreadNote } from '@/types/thread-notes';
import { useOpenApiRequest } from '@/threads/panels/preview/requests/OpenApiRequestContext';
import { useLiveSnapshot } from '@/threads/presence/useLiveLayer';
import { notesCountLabel, trayState, trayWhere } from './trayState';

/** How many minis the tray draws before it counts the rest. */
const MINIS_SHOWN = 5;

function Minis({ notes, isLayerOn }: { notes: ThreadNote[]; isLayerOn: boolean }) {
    const openApiRequest = useOpenApiRequest();

    return (
        <span className="inline-flex items-center gap-[3px]">
            {notes.slice(0, MINIS_SHOWN).map((note) => {
                const mini = note.state === 'done' ? note.outcome === 'not_done' ? <Minus size={10} aria-hidden /> : <Check size={10} aria-hidden /> : note.number;
                const props = { className: 'note-mini', 'data-testid': 'note-mini', 'data-done': note.state === 'done', 'data-person-colour': isLayerOn ? (note.author?.colour ?? undefined) : undefined };

                // A note on an API response opens that response in the Requests view.
                return isApiResponseNote(note) && note.anchor.requestId !== null ? (
                    <button key={note.id} type="button" {...props} className="note-mini cursor-pointer" aria-label={`Open the response of note ${note.number}`} onClick={() => openApiRequest(note.anchor.requestId as string, note.anchor.responseId, note.anchor.threadId ?? undefined, note.anchor.app ?? undefined)}>
                        {mini}
                    </button>
                ) : (
                    <span key={note.id} {...props}>
                        {mini}
                    </span>
                );
            })}
            {notes.length > MINIS_SHOWN && <span className="text-[11px] text-muted">+{notes.length - MINIS_SHOWN}</span>}
        </span>
    );
}

type Props = {
    threadId: string;
    notes: ThreadNote[];
    waitingSendKeys: string[];
    runningSendKey: string | null;
    isLayerOn: boolean;
    onSend: (sendKey: string) => Promise<void>;
    onStop?: () => void;
};

/** The pill at the foot of the dock that collects notes, sends them as one request and follows them until Yak answers. */
export function NotesTray({ threadId, notes, waitingSendKeys, runningSendKey, isLayerOn, onSend, onStop }: Props) {
    const [isSending, setIsSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const tray = trayState(notes, waitingSendKeys, runningSendKey);
    const live = useLiveSnapshot();
    const writingCount = isLayerOn && live.threadId === threadId ? Object.keys(live.state.drafts).length : 0;

    if (tray.state === 'none') {
        return null;
    }

    const send = async (): Promise<void> => {
        setIsSending(true);
        setError(null);

        try {
            await onSend(crypto.randomUUID());
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'The notes were not sent. Try again.');
        } finally {
            setIsSending(false);
        }
    };

    return (
        // Files and Preview both end in a bar, so the tray floats above it.
        <div className="absolute bottom-[66px] left-1/2 z-30 flex -translate-x-1/2 flex-col items-center gap-1.5">
            {error !== null && tray.state === 'notes' && (
                <p className="rounded-control border border-hair bg-panel px-2.5 py-1 text-[12px] text-fail shadow-overlay" role="alert" data-testid="notes-tray-error">
                    {error}
                </p>
            )}
            <div className="flex h-11 items-center gap-2.5 whitespace-nowrap rounded-[10px] border border-hair bg-panel px-3.5 text-[12.5px] text-body shadow-overlay max-sm:max-w-[calc(100vw-24px)] max-sm:overflow-hidden" data-testid="notes-tray" data-tray-state={tray.state}>
                {tray.state === 'notes' && (
                    <>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        {writingCount === 0 ? (
                            <>
                                <span>
                                    <b className="font-semibold">{tray.count}</b> {tray.count === 1 ? 'note' : 'notes'} for Yak
                                </span>
                                <span className="-ml-1 text-muted max-sm:hidden">{trayWhere(tray.notes)}</span>
                            </>
                        ) : (
                            <span data-testid="notes-tray-writing">
                                <b className="font-semibold">{tray.count} ready</b>, {writingCount} still being written
                            </span>
                        )}
                        <Button variant="primary" className="-mr-2 h-[30px]" icon={<ArrowUp size={13} />} disabled={isSending} onClick={() => void send()} data-testid="notes-tray-send">
                            Send to Yak
                        </Button>
                    </>
                )}
                {tray.state === 'waiting' && (
                    <>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        <span>
                            <b className="font-semibold">{tray.count}</b> {tray.count === 1 ? 'note waits' : 'notes wait'} in the queue
                        </span>
                    </>
                )}
                {tray.state === 'working' && (
                    <>
                        <LoaderCircle size={14} className="activity-spin text-muted" aria-hidden />
                        <span>
                            Yak is working on <b className="font-semibold">{notesCountLabel(tray.count)}</b>
                        </span>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        <Button variant="secondary" className="-mr-2 h-[30px]" icon={<Square size={11} />} onClick={onStop ?? (() => router.post(stop.url(threadId), {}, { preserveScroll: true }))} data-testid="notes-tray-stop">
                            Stop
                        </Button>
                    </>
                )}
                {tray.state === 'done' && (
                    <>
                        <Minis notes={tray.notes} isLayerOn={isLayerOn} />
                        <span>
                            <b className="font-semibold">{notesCountLabel(tray.count)}</b> done
                        </span>
                    </>
                )}
            </div>
        </div>
    );
}

/** The pill that says how to leave a note on a shared file while the tray has nothing to show. */
export function NotesHint({ kind }: { kind: 'idle' | 'mode' }) {
    return (
        <div className="pointer-events-none absolute bottom-[50px] left-1/2 z-30 flex -translate-x-1/2 justify-center max-sm:w-[calc(100vw-24px)]">
            <p className="rounded-[10px] border border-hair bg-panel px-3.5 py-2.5 text-[12.5px] text-muted shadow-overlay" data-testid="notes-hint" data-hint={kind}>
                {kind === 'idle' ? 'Turn on Add note or press N, then click anything to leave a note for Yak' : 'Click anything to pin a note. Esc cancels.'}
            </p>
        </div>
    );
}
