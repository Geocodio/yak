import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { NotesHint } from '@/threads/notes/NotesTray';
import { trayState } from '@/threads/notes/trayState';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { OutputStage } from '@/threads/output/OutputStage';
import { currentVersion } from '@/threads/output/outputTargets';
import { raw } from '@/routes/shared-files';
import { isSharedFileNote, type SharedFileNote } from '@/types/thread-notes';
import type { SharedFile, ThreadData } from '@/types/threads';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import { PointerToggle } from './PointerToggle';
import type { PanelProps } from '@/threads/panels';
import { FollowChip } from './FollowChip';
import { SharedFileBar } from './SharedFileBar';

type Props = {
    file: SharedFile;
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    picker: ReactNode;
    focusNoteNumber?: number | null;
    focusToken?: number;
    thread: ThreadData;
    follow?: PanelProps['follow'];
};

function isTypingTarget(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable);
}

/** One shared HTML file in the dock: the bar, the framed file with its pins, and the note mode hints. */
export function SharedFileView({ file, notes, isLayerOn, picker, focusNoteNumber = null, focusToken = 0, thread, follow = null }: Props) {
    const [isNoteMode, setIsNoteMode] = useState(false);
    const [isBefore, setIsBefore] = useState(false);
    const version = currentVersion(file);
    const spot = isBefore ? null : { target: `file:${file.id}`, path: null };
    const live = useLiveSpot(thread, spot);
    // The followed teammate's scroll applies only while they are on this very file.
    const followScrollY = follow !== null && live.others.some((person) => person.id === follow.person.id) ? follow.scrollY : null;
    const isBeforeRef = useRef(isBefore);
    isBeforeRef.current = isBefore;

    const src = isBefore ? raw.url({ publicId: file.id }, { query: { version: version - 1 } }) : raw.url({ publicId: file.id }, { query: { notes: 1, version } });
    const shownNotes = useMemo(() => (isBefore ? [] : notes.notes.filter((note): note is SharedFileNote => isSharedFileNote(note) && note.anchor.artifactId === file.id)), [isBefore, notes.notes, file.id]);

    const handleKey = useCallback((key: 'n' | 'Escape') => {
        if (key === 'Escape') {
            setIsNoteMode(false);
        } else if (!isBeforeRef.current) {
            setIsNoteMode((on) => !on);
        }
    }, []);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.metaKey || event.ctrlKey || event.altKey || isTypingTarget(event.target)) {
                return;
            }
            if (event.key === 'n' || event.key === 'N') {
                handleKey('n');
            } else if (event.key === 'Escape') {
                handleKey('Escape');
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [handleKey]);

    const changeBefore = (before: boolean): void => {
        setIsBefore(before);
        setIsNoteMode(false);
    };

    const isTrayHidden = trayState(notes.notes, notes.waitingSendKeys, null).state === 'none';

    return (
        <div className="relative flex min-h-0 flex-1 flex-col" data-testid="shared-file-view" data-file-id={file.id}>
            <ReportSpot spot={{ target: `file:${file.id}`, path: isBefore ? 'before' : null }} />
            <SharedFileBar file={file} isLayerOn={isLayerOn} isNoteMode={isNoteMode} onNoteModeChange={setIsNoteMode} isBefore={isBefore} onBeforeChange={changeBefore} picker={picker} following={follow === null ? null : <FollowChip person={follow.person} onStop={follow.onStop} />} pointerToggle={live.others.length > 0 ? <PointerToggle isVisible={live.isPointerVisible} onChange={liveLayer.setPointerVisible} /> : null} />
            <OutputStage
                src={src}
                title={`${file.name}, version ${isBefore ? version - 1 : version}`}
                artifactId={file.id}
                version={isBefore ? version - 1 : version}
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
                followScrollY={followScrollY}
            />
            {isTrayHidden && !isBefore && <NotesHint kind={isNoteMode ? 'mode' : 'idle'} />}
        </div>
    );
}
