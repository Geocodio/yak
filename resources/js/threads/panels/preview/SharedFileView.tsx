import { useCallback, useMemo, useRef, useState, type ReactNode } from 'react';
import { NotesHint } from '@/threads/notes/NotesTray';
import { sharedFilePlaceKey } from '@/threads/notes/notePlaces';
import { useReportNotesHere } from '@/threads/notes/notesHere';
import { trayState } from '@/threads/notes/trayState';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { OutputStage } from '@/threads/output/OutputStage';
import { useNoteModeKeys } from '@/threads/output/useNoteModeKeys';
import { currentVersion } from '@/threads/output/outputTargets';
import { raw } from '@/routes/shared-files';
import { isSharedFileNote, type SharedFileNote } from '@/types/thread-notes';
import type { SharedFile, ThreadData } from '@/types/threads';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import { PointerToggle } from './PointerToggle';
import type { PanelProps } from '@/threads/panels';
import { FollowChip } from './FollowChip';
import { MarkdownSource } from './MarkdownSource';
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

/** One shared HTML or Markdown file in the dock: the bar, the framed file with its pins or a Markdown file's source, and the note mode hints. */
export function SharedFileView({ file, notes, isLayerOn, picker, focusNoteNumber = null, focusToken = 0, thread, follow = null }: Props) {
    const [isNoteMode, setIsNoteMode] = useState(false);
    // Null follows the latest version, also when a new one arrives.
    const [pickedVersion, setPickedVersion] = useState<number | null>(null);
    const latest = currentVersion(file);
    const version = pickedVersion ?? latest;
    const isEarlier = version !== latest;
    const isMarkdown = file.name.toLowerCase().endsWith('.md');
    const [isSource, setIsSource] = useState(false);
    const isSourceShown = isMarkdown && isSource;
    // A note picked from the tray shows the latest version, formatted, where the note is pinned.
    const [sourceFocusToken, setSourceFocusToken] = useState(focusToken);
    if (sourceFocusToken !== focusToken) {
        setSourceFocusToken(focusToken);
        setIsSource(false);
        setPickedVersion(null);
    }
    const spot = isEarlier ? null : { target: `file:${file.id}`, path: null };
    const live = useLiveSpot(thread, spot);
    useReportNotesHere(isEarlier ? null : sharedFilePlaceKey(file.id));
    // The followed teammate's scroll applies only while they are on this very file.
    const followScrollY = follow !== null && live.others.some((person) => person.id === follow.person.id) ? follow.scrollY : null;
    // Note mode stays off while there is nothing to pin a note on: an earlier version, or a Markdown file's source.
    const isNoteModeBlockedRef = useRef(isEarlier || isSourceShown);
    isNoteModeBlockedRef.current = isEarlier || isSourceShown;

    const src = isEarlier ? raw.url({ publicId: file.id }, { query: { version } }) : raw.url({ publicId: file.id }, { query: { notes: 1, version } });
    const shownNotes = useMemo(() => (isEarlier ? [] : notes.notes.filter((note): note is SharedFileNote => isSharedFileNote(note) && note.anchor.artifactId === file.id)), [isEarlier, notes.notes, file.id]);

    const handleKey = useCallback((key: 'n' | 'Escape') => {
        if (key === 'Escape') {
            setIsNoteMode(false);
        } else if (!isNoteModeBlockedRef.current) {
            setIsNoteMode((on) => !on);
        }
    }, []);

    useNoteModeKeys(handleKey);

    const changeVersion = (picked: number): void => {
        setPickedVersion(picked === latest ? null : picked);
        setIsNoteMode(false);
    };

    const changeSource = (source: boolean): void => {
        setIsSource(source);
        setIsNoteMode(false);
    };

    const isTrayHidden = trayState(notes.notes, notes.waitingSendKeys, null).state === 'none';

    return (
        <div className="relative flex min-h-0 flex-1 flex-col" data-testid="shared-file-view" data-file-id={file.id}>
            <ReportSpot spot={{ target: `file:${file.id}`, path: isEarlier ? 'before' : null }} />
            <SharedFileBar file={file} isLayerOn={isLayerOn} isNoteMode={isNoteMode} onNoteModeChange={setIsNoteMode} version={version} onVersionChange={changeVersion} isSource={isMarkdown ? isSource : null} onSourceChange={changeSource} picker={picker} following={follow === null ? null : <FollowChip person={follow.person} onStop={follow.onStop} />} pointerToggle={live.others.length > 0 ? <PointerToggle isVisible={live.isPointerVisible} onChange={liveLayer.setPointerVisible} /> : null} />
            {isSourceShown ? (
                <MarkdownSource url={raw.url({ publicId: file.id }, { query: { source: 1, version } })} fileName={file.name} />
            ) : (
                <OutputStage
                    src={src}
                    title={`${file.name}, version ${version}`}
                    target={{ kind: 'shared_file', artifactId: file.id, version }}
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
            )}
            {isTrayHidden && !isEarlier && !isSourceShown && <NotesHint kind={isNoteMode ? 'mode' : 'idle'} />}
        </div>
    );
}
