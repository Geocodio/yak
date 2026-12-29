import { Button } from '@geocodio/console-ui';
import { FileText } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { BeforeAndAfter } from '@/components/ideas/screen/BeforeAndAfter';
import { pageName } from '@/components/ideas/screen/ideaScreen';
import { WhereWeAre } from '@/components/ideas/screen/WhereWeAre';
import { NotesHint } from '@/threads/notes/NotesTray';
import { sharedFilePlaceKey } from '@/threads/notes/notePlaces';
import { useReportNotesHere } from '@/threads/notes/notesHere';
import { trayState } from '@/threads/notes/trayState';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { OutputStage } from '@/threads/output/OutputStage';
import { DESIGN_WIDTH } from '@/threads/output/pageScale';
import { LOAD_DOUBT_MS } from '@/threads/output/usePageLoad';
import { useNoteModeKeys } from '@/threads/output/useNoteModeKeys';
import { currentVersion, isVersionKept } from '@/threads/output/outputTargets';
import { raw } from '@/routes/shared-files';
import { isSharedFileNote, type SharedFileNote } from '@/types/thread-notes';
import type { SharedFile, ThreadData } from '@/types/threads';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import { PointerToggle } from './PointerToggle';
import type { PanelProps } from '@/threads/panels';
import { FollowChip } from './FollowChip';
import { MarkdownSource } from './MarkdownSource';
import { PreviewCard } from './PreviewStateCard';
import { SharedFileBar } from './SharedFileBar';
import { PageSizeSwitch } from './Switch';

type Props = {
    file: SharedFile;
    /** The file was offered as a design, so it is laid out as on a desktop and scaled to the room it has. */
    isDesign?: boolean;
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    picker: ReactNode;
    focusNoteNumber?: number | null;
    focusToken?: number;
    thread: ThreadData;
    follow?: PanelProps['follow'];
    /** On the screen of an idea: the version to open, null for the latest, and what the person does with the page. */
    idea?: { version: number | null; onVersionPick: (isEarlier: boolean) => void; onAskYak?: (text: string) => void } | null;
};

/** One shared HTML or Markdown file in the dock: the bar, the framed file with its pins or a Markdown file's source, and the note mode hints. */
export function SharedFileView({ file, isDesign = false, notes, isLayerOn, picker, focusNoteNumber = null, focusToken = 0, thread, follow = null, idea = null }: Props) {
    const [isNoteMode, setIsNoteModeOn] = useState(false);
    // Null follows the latest version, also when a new one arrives.
    const [pickedVersion, setPickedVersion] = useState<number | null>(idea?.version ?? null);
    const latest = currentVersion(file);
    const version = pickedVersion ?? latest;
    const isEarlier = version !== latest;
    const parts = file.page?.parts ?? null;
    const [isPageAsMade, setIsPageAsMade] = useState(focusNoteNumber !== null);
    const [isComparing, setIsComparing] = useState(false);
    const canCompare = idea !== null && version > 1 && isVersionKept(file, version - 1) && file.page?.isGone !== true;
    const isCompared = canCompare && isComparing;
    const isGone = !isEarlier && file.page?.isGone === true;
    const arePartsShown = idea !== null && parts !== null && !isEarlier && !isPageAsMade && !isCompared && !isGone;
    // A note is pinned on the page itself, so pointing at something leaves the view that Yak draws and the comparison.
    const setIsNoteMode = useCallback((next: boolean | ((on: boolean) => boolean)): void => {
        setIsNoteModeOn(next);
        setIsPageAsMade(true);
        setIsComparing(false);
    }, []);
    const [loadCount, setLoadCount] = useState(0);
    const [isLoadDoubted, setIsLoadDoubted] = useState(false);
    const isReadyRef = useRef(false);
    const doubtTimer = useRef(0);
    const markReady = useCallback((isReady: boolean): void => {
        isReadyRef.current = isReady;
        if (isReady) {
            window.clearTimeout(doubtTimer.current);
            setIsLoadDoubted(false);
        }
    }, []);
    useEffect(() => () => window.clearTimeout(doubtTimer.current), []);
    /** The notes script of every page answers at once; a frame that loaded without it shows an error in place of the page. */
    const checkLoad = (): void => {
        window.clearTimeout(doubtTimer.current);
        doubtTimer.current = window.setTimeout(() => setIsLoadDoubted(!isReadyRef.current), LOAD_DOUBT_MS);
    };
    const isMarkdown = file.name.toLowerCase().endsWith('.md');
    const [isFit, setIsFit] = useState(true);
    const [isSource, setIsSource] = useState(false);
    const isSourceShown = isMarkdown && isSource;
    // A note picked from the tray shows the latest version, formatted, where the note is pinned.
    const [sourceFocusToken, setSourceFocusToken] = useState(focusToken);
    if (sourceFocusToken !== focusToken) {
        setSourceFocusToken(focusToken);
        setIsSource(false);
        setPickedVersion(idea?.version ?? null);
        setIsComparing(false);
        if (focusNoteNumber !== null) {
            setIsPageAsMade(true);
        }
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
            setIsNoteModeOn(false);
        } else if (!isNoteModeBlockedRef.current) {
            setIsNoteMode((on) => !on);
        }
    }, [setIsNoteMode]);

    useNoteModeKeys(handleKey);

    const changeVersion = (picked: number): void => {
        setPickedVersion(picked === latest ? null : picked);
        setIsNoteModeOn(false);
        idea?.onVersionPick(picked !== latest);
    };

    const changeSource = (source: boolean): void => {
        setIsSource(source);
        setIsNoteModeOn(false);
    };

    const isTrayHidden = trayState(notes.notes, notes.waitingSendKeys, null, notes.answeredSendKey).state === 'none';
    // The idle hint is for a thread without notes; it never takes the place of a tray that has just left.
    const isHintShown = isTrayHidden && (isNoteMode || notes.notes.length === 0);

    return (
        <div className="relative flex min-h-0 flex-1 flex-col" data-testid="shared-file-view" data-file-id={file.id}>
            <ReportSpot spot={{ target: `file:${file.id}`, path: isEarlier ? 'before' : null }} />
            <SharedFileBar file={file} pageSize={isDesign && !isSourceShown && !isCompared && !arePartsShown && !isGone ? <PageSizeSwitch isFit={isFit} onChange={setIsFit} /> : null} isLayerOn={isLayerOn} isNoteMode={isNoteMode} onNoteModeChange={setIsNoteMode} version={version} onVersionChange={changeVersion} isSource={isMarkdown ? isSource : null} onSourceChange={changeSource} picker={picker} following={follow === null ? null : <FollowChip person={follow.person} onStop={follow.onStop} />} pointerToggle={live.others.length > 0 ? <PointerToggle isVisible={live.isPointerVisible} onChange={liveLayer.setPointerVisible} /> : null} idea={idea === null ? null : { isComparing: isCompared, onCompare: canCompare ? (on) => { setIsComparing(on); setIsNoteModeOn(false); setIsSource(false); } : null, switches: parts !== null && !isEarlier && !isCompared && !isGone && (
                <button type="button" onClick={() => { setIsPageAsMade(arePartsShown); setIsNoteModeOn(false); }} className="h-7 max-sm:h-9 cursor-pointer rounded-control px-2 text-[12.5px] whitespace-nowrap text-muted hover:bg-panel-2 hover:text-body" data-testid="summary-switch">{arePartsShown ? 'Show the page' : 'Show the four parts'}</button>
            ) }} />
            {idea !== null && isLoadDoubted && !isGone && !isCompared && !arePartsShown && !isSourceShown && !isEarlier && (
                <div role="status" className="flex shrink-0 flex-wrap items-center gap-2 border-b border-hair bg-warn-soft px-3 py-2 text-[12.5px] text-body" data-testid="page-load-doubt">
                    <span className="min-w-0 flex-1">This page did not load well.</span>
                    <Button variant="secondary" onClick={() => { setIsLoadDoubted(false); setLoadCount((count) => count + 1); }}>Try again</Button>
                </div>
            )}
            {idea !== null && isGone ? (
                <PreviewCard testId="page-gone" icon={<FileText size={17} aria-hidden />} title="The file of this page is gone" subtitle="What was said about it is still in the conversation.">
                    {idea.onAskYak !== undefined && <div><Button variant="secondary" onClick={() => idea.onAskYak?.(`Make the page "${pageName(file)}" again.`)}>Ask Yak to make it again</Button></div>}
                </PreviewCard>
            ) : isCompared ? (
                <BeforeAndAfter file={file} version={version} />
            ) : arePartsShown && parts !== null ? (
                <WhereWeAre parts={parts} onAnswer={idea?.onAskYak === undefined ? undefined : (question) => idea.onAskYak?.(`About "${question}": `)} />
            ) : isSourceShown ? (
                <MarkdownSource url={raw.url({ publicId: file.id }, { query: { source: 1, version } })} fileName={file.name} />
            ) : (
                <OutputStage
                    src={src}
                    title={`${idea === null ? file.name : pageName(file)}, version ${version}`}
                    {...(idea === null || isEarlier ? {} : { loadCount, onReadyChange: markReady, onFrameLoad: checkLoad })}
                    target={{ kind: 'shared_file', artifactId: file.id, version }}
                    pageWidth={isDesign ? DESIGN_WIDTH : null}
                    isFit={isFit}
                    isNoteMode={isNoteMode}
                    notes={notes}
                    shownNotes={shownNotes}
                    focusNoteNumber={focusNoteNumber}
                    focusToken={focusToken}
                    isLayerOn={isLayerOn}
                    onKey={handleKey}
                    onNoteSaved={() => setIsNoteModeOn(false)}
                    thread={thread}
                    spot={spot}
                    followScrollY={followScrollY}
                />
            )}
            {isHintShown && !isEarlier && !isSourceShown && !isCompared && !arePartsShown && !isGone && <NotesHint kind={isNoteMode ? 'mode' : 'idle'} label={idea === null ? undefined : 'Point at something'} />}
        </div>
    );
}
