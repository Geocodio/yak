import { cn } from '@geocodio/console-ui';
import { useCallback, useEffect, useMemo, useState, type ReactNode } from 'react';
import { NotesHint } from '@/threads/notes/NotesTray';
import { appPlaceKey } from '@/threads/notes/notePlaces';
import { useReportNotesHere } from '@/threads/notes/notesHere';
import { trayState } from '@/threads/notes/trayState';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { OutputStage } from '@/threads/output/OutputStage';
import { useNoteModeKeys } from '@/threads/output/useNoteModeKeys';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import { isAppNote, type AppNote } from '@/types/thread-notes';
import type { ThreadAppNotes, ThreadData } from '@/types/threads';
import { AppNotesUnavailable } from './AppNotesUnavailable';
import { NoteModeToggle } from './NoteModeToggle';
import { PointerToggle } from './PointerToggle';
import type { PreviewPageState } from './previewTroubleRules';
import { APP_NOTES_READY_MS, appNotesUnavailableReason, previewReferrerPolicy, previewSandbox, widthFor, type DeviceWidth } from './previewState';

export type FramedPage = {
    /** The page is drawn. */
    isReady: boolean;
    /** Rises each time a page starts in the frame. */
    startCount: number;
    /** What is wrong with it. */
    state: PreviewPageState;
    /** The page the frame is on, which a click in the app changes; null before its first report. */
    location: string | null;
};

type Props = {
    thread: ThreadData;
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    /** The framed address: the preview's origin plus the page path. */
    address: string;
    path: string;
    /** The non-default app that is framed; null for the default app. Notes belong to one app. */
    app: string | null;
    device: DeviceWidth;
    reloadKey: number;
    title: string;
    appNotes: ThreadAppNotes;
    focusNoteNumber?: number | null;
    focusToken?: number;
    /** Draws the toolbar, with the switches this view owns placed in it. */
    renderToolbar: (switches: { noteToggle: ReactNode; pointerToggle: ReactNode }) => ReactNode;
    /** Drawn over the frame, such as the Live pill. */
    overlay?: ReactNode;
    /** Drawn over the framed page only: why it does not show. */
    trouble?: ReactNode;
    /** Told what the framed page says about itself. */
    onPageChange: (page: FramedPage) => void;
    /** Called when the frame's load event fires. */
    onFrameLoaded?: () => void;
};

/**
 * The running app in the Preview tab with notes: the toolbar with Add note, the framed app inside the stage, and the
 * line that says why notes are unavailable when the app's page never starts the notes script.
 */
export function AppPreviewView({ thread, notes, isLayerOn, address, path, app, device, reloadKey, title, appNotes, focusNoteNumber = null, focusToken = 0, renderToolbar, overlay = null, trouble = null, onPageChange, onFrameLoaded }: Props) {
    const [isNoteMode, setIsNoteMode] = useState(false);
    const [isReady, setIsReady] = useState(false);
    const [startCount, setStartCount] = useState(0);
    const [loadCount, setLoadCount] = useState(0);
    const [hasTimedOut, setHasTimedOut] = useState(false);
    const [location, setLocation] = useState<string | null>(null);
    const [pageState, setPageState] = useState<PreviewPageState>(null);
    const [frameLoad, setFrameLoad] = useState(0);
    const origin = useMemo(() => new URL(address).origin, [address]);
    const spot = useMemo(() => ({ target: 'app', path, app }), [path, app]);
    const live = useLiveSpot(thread, spot);

    // A new address or a reload starts the wait for the script again.
    useEffect(() => {
        setIsReady(false);
        setLoadCount(0);
        setHasTimedOut(false);
        setLocation(null);
    }, [address, reloadKey]);

    useEffect(() => onPageChange({ isReady, startCount, state: pageState, location }), [isReady, startCount, pageState, location, onPageChange]);

    // Show pin for a note on another page than the frame is on. When the address already names the note's page, as it
    // does after a person clicks through the app, only a fresh load takes the frame back there.
    useEffect(() => {
        const note = focusNoteNumber === null ? undefined : notes.notes.find((candidate) => candidate.number === focusNoteNumber);

        if (note !== undefined && isAppNote(note) && location !== null && location !== note.anchor.path && path.split('#')[0] === note.anchor.path) {
            setFrameLoad((count) => count + 1);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- moves the frame only when a note is focused, not when the page or notes change
    }, [focusNoteNumber, focusToken]);

    // The script has a few seconds after each page load to say it is ready. The proxy's own page never has the script.
    const isUnreachable = pageState?.kind === 'unreachable';

    useEffect(() => {
        if (loadCount === 0 || isReady || isUnreachable) {
            setHasTimedOut(false);

            return;
        }

        const timer = window.setTimeout(() => setHasTimedOut(true), APP_NOTES_READY_MS);

        return () => window.clearTimeout(timer);
    }, [loadCount, isReady, isUnreachable]);

    const reason = appNotesUnavailableReason({ isSafari: false, isReady, hasTimedOut });
    const pagePath = location ?? path.split('#')[0];
    useReportNotesHere(appPlaceKey(app, pagePath));
    const shownNotes = useMemo(() => notes.notes.filter((note): note is AppNote => isAppNote(note) && note.anchor.app === app && note.anchor.path === pagePath), [notes.notes, app, pagePath]);

    const handleKey = useCallback(
        (key: 'n' | 'Escape') => {
            if (key === 'Escape') {
                setIsNoteMode(false);
            } else if (isReady) {
                setIsNoteMode((on) => !on);
            }
        },
        [isReady],
    );

    useNoteModeKeys(handleKey);

    useEffect(() => {
        if (!isReady) {
            setIsNoteMode(false);
        }
    }, [isReady]);

    const isTrayHidden = trayState(notes.notes, notes.waitingSendKeys, null, notes.answeredSendKey).state === 'none';
    // The idle hint is for a thread without notes; it never takes the place of a tray that has just left.
    const isHintShown = isTrayHidden && (isNoteMode || notes.notes.length === 0);

    return (
        <div className="relative flex min-h-0 flex-1 flex-col" data-testid="app-preview-view">
            {renderToolbar({
                noteToggle: <NoteModeToggle isNoteMode={isNoteMode} onChange={setIsNoteMode} isDisabled={!isReady} />,
                pointerToggle: live.others.length > 0 ? <PointerToggle isVisible={live.isPointerVisible} onChange={liveLayer.setPointerVisible} /> : null,
            })}
            {reason === 'not_ready' && trouble === null && pageState === null && <AppNotesUnavailable reason={reason} appNotes={appNotes} />}
            <div className={cn('relative flex min-h-0 flex-1 justify-center overflow-auto', device !== 'desktop' && 'bg-panel-2 p-4')} data-testid="preview-frame-wrap">
                <div style={{ width: widthFor(device) }} className={cn('flex h-full max-w-full flex-col overflow-hidden', device !== 'desktop' && 'rounded-card border border-hair')}>
                    <OutputStage
                        key={reloadKey}
                        loadCount={frameLoad}
                        src={address}
                        title={title}
                        target={{ kind: 'app', path, app }}
                        sandbox={previewSandbox}
                        referrerPolicy={previewReferrerPolicy}
                        origin={origin}
                        onFrameLoad={() => {
                            setLoadCount((count) => count + 1);
                            onFrameLoaded?.();
                        }}
                        onReadyChange={setIsReady}
                        onStartCountChange={setStartCount}
                        onLocationChange={setLocation}
                        onPageStateChange={setPageState}
                        isNoteMode={isNoteMode}
                        notes={notes}
                        shownNotes={shownNotes}
                        focusNoteNumber={focusNoteNumber}
                        focusToken={focusToken}
                        isLayerOn={isLayerOn}
                        onKey={handleKey}
                        onNoteSaved={() => setIsNoteMode(false)}
                        thread={thread}
                        spot={spot}
                    />
                </div>
                {trouble}
            </div>
            {overlay}
            {isHintShown && isReady && <NotesHint kind={isNoteMode ? 'mode' : 'idle'} />}
        </div>
    );
}
