import { Checkbox, cn } from '@geocodio/console-ui';
import { ChevronDown, ChevronRight, ExternalLink } from 'lucide-react';
import { memo, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { DiffSkeleton } from '@/threads/panels/changes/DiffSkeleton';
import { DiffViewer, type InlineMarker } from '@/threads/panels/changes/DiffViewer';
import type { DiffSelection } from '@/threads/panels/changes/diffNotes';
import { StatusTile } from '@/threads/panels/changes/StatusTile';
import { selectionRange } from '@/threads/notes/noteRanges';
import type { ReviewFile, ReviewThread, YakFinding } from '@/types/review-page';
import { DraftCard, FindingCard, ThreadCard } from './CommentCards';
import { SpotEditor } from './CommentEditor';
import type { ShownComment } from './draftChanges';
import { codePlace, parsePlace } from './place';
import { PlaceQuestions } from './questions/QuestionsList';
import type { Range } from './ranges';
import { asDiffFile, loadFile } from './reviewFiles';
import { useReview } from './ReviewContext';

const LINE_HEIGHT = 20;
/** How far outside the scrolling box a diff is drawn already, so a person never scrolls into an empty file. */
const EARLY = '1200px 0px';

/** True once the element came near the window. A change with hundreds of files then draws only what somebody looks at. */
function useIsNear(): [React.RefObject<HTMLDivElement | null>, boolean] {
    const ref = useRef<HTMLDivElement>(null);
    const [isNear, setIsNear] = useState(false);

    useEffect(() => {
        if (ref.current === null || isNear) {
            return undefined;
        }

        const observer = new IntersectionObserver((entries) => entries.some((entry) => entry.isIntersecting) && setIsNear(true), { root: ref.current.closest('[data-review-scroller]'), rootMargin: EARLY });
        observer.observe(ref.current);

        return () => observer.disconnect();
    }, [isNear]);

    return [ref, isNear];
}

/** Not on any line of the diff: the viewer then shows the note above the code. */
const NO_LINE = -1;

const indented = 'mx-auto max-w-[46rem] px-3 py-2.5';

type Props = {
    file: ReviewFile;
    range: Range;
    mode: 'unified' | 'split';
    isOpen: boolean;
    onToggle: (path: string, isOpen: boolean) => void;
    onViewed: (path: string, isViewed: boolean) => void;
    isAllShown: boolean | undefined;
    threads: ReviewThread[];
    findings: YakFinding[];
    comments: ShownComment[];
    isCurrent: boolean;
    /** The places of this file that have answers, one per line. A string, so a growing answer draws no file again. */
    asked?: string;
    /** False for a file that the pull request does not change. */
    isChanged?: boolean;
};

const NO_FINDINGS: YakFinding[] = [];

/** One file of the change with everything people and Yak said about its lines. */
export const FileCard = memo(function FileCard({ file, range, mode, isOpen, onToggle, onViewed, isAllShown, threads, findings, comments, isCurrent, asked = '', isChanged = true }: Props) {
    const { address, pull, headSha, draft, spot, openSpot, isPhone, areCommentsShown } = useReview();
    const [body, isNear] = useIsNear();
    const diffFile = useMemo(() => asDiffFile(file), [file]);
    const cut = file.path.lastIndexOf('/');
    const viewed = draft.viewed[file.path];
    const shownSha = range.kind === 'commit' ? range.commit.sha : headSha;
    // The numbers of the old side belong to the base branch only when the whole change shows.
    const isNumbered = (side: 'old' | 'new') => shownSha === headSha && (side === 'new' || range.kind === 'all');
    const load = useCallback(() => loadFile(address, shownSha, file.path), [address, shownSha, file.path]);
    const isWriting = spot?.path === file.path;

    const inline: InlineMarker[] = [
        ...(areCommentsShown ? [
            ...findings.map((finding) => ({ id: `finding-${finding.id}`, side: 'new' as const, line: isNumbered('new') ? finding.line : NO_LINE, node: <div className={indented}><FindingCard finding={finding} /></div> })),
            ...threads.map((thread) => ({ id: thread.id, side: thread.side, line: isNumbered(thread.side) ? (thread.line ?? NO_LINE) : NO_LINE, node: <div className={indented}><ThreadCard thread={thread} /></div> })),
            ...comments.map((comment) => {
                const place = parsePlace(comment.place);
                const side = place.kind === 'code' ? place.side : 'new';

                return { id: `draft-${comment.key}`, side, line: place.kind === 'code' && isNumbered(side) ? place.line : NO_LINE, node: <div className={indented}><DraftCard comment={comment} /></div> };
            }),
        ] : []),
        ...(asked === '' ? [] : asked.split('\n')).map((key) => {
            const place = parsePlace(key);
            const side = place.kind === 'code' ? place.side : 'new';

            return { id: `asked-${key}`, side, line: place.kind === 'code' && isNumbered(side) ? place.line : NO_LINE, node: <div className={indented}><PlaceQuestions place={key} /></div> };
        }),
        ...(isWriting && !isPhone && spot.selection !== undefined ? [{ id: 'spot', side: spot.selection.side, line: selectionRange(spot.selection.anchorLine, spot.selection.focusLine).endLine, node: <div className={indented}><SpotEditor spot={spot} /></div> }] : []),
    ];

    const onSelect = (selection: DiffSelection, lines: string[]) => {
        const { startLine, endLine } = selectionRange(selection.anchorLine, selection.focusLine);
        openSpot({
            place: codePlace(file.path, selection.side, endLine),
            startLine: startLine === endLine ? null : startLine,
            quote: lines.join('\n'),
            headSha: shownSha,
            // GitHub has no line for a file without changes, nor for the old side of another comparison.
            isKept: !isChanged || !(selection.side === 'new' || range.kind === 'all'),
            textKey: codePlace(file.path, selection.side, selection.anchorLine),
            path: file.path,
            selection,
        });
    };

    const isReadable = !diffFile.isBinary && !diffFile.isTooLarge;

    return (
        <article className={cn('mb-3 overflow-clip rounded-card border bg-panel', isCurrent ? 'border-hair-strong' : 'border-hair')} data-review-file={file.path} data-testid="review-file" aria-label={file.path}>
            <header className={cn('sticky top-0 z-10 flex min-h-12 items-center gap-2.5 bg-panel px-3 py-1.5', isOpen && 'border-b border-hair')}>
                <button type="button" onClick={() => onToggle(file.path, !isOpen)} aria-expanded={isOpen} aria-label={`${isOpen ? 'Close' : 'Open'} ${file.path}`} className="-m-1.5 shrink-0 cursor-pointer rounded-control p-1.5 text-muted hover:text-body">
                    {isOpen ? <ChevronDown size={14} aria-hidden /> : <ChevronRight size={14} aria-hidden />}
                </button>
                {isChanged && <StatusTile status={diffFile.status} />}
                <div className="min-w-0 flex-1 font-mono text-[12.5px] leading-[17px]">
                    <p className="m-0 truncate font-medium" title={file.path}>{file.path.slice(cut + 1)}</p>
                    <p className="m-0 truncate text-[11.5px] text-muted">{file.oldPath !== null && file.oldPath !== file.path ? `was ${file.oldPath}` : cut < 0 ? 'in the first folder' : file.path.slice(0, cut)}</p>
                </div>
                {isChanged && (
                    <>
                        <span className={cn('tnum shrink-0 font-mono text-[12px] max-sm:hidden', file.additions + file.deletions === 0 && 'hidden')}><span className="text-ok">+{file.additions}</span> <span className="text-fail">-{file.deletions}</span></span>
                        {viewed === 'changed' && <span className="shrink-0 rounded-chip bg-info-soft px-1.5 py-0.5 text-[11.5px] text-info">New changes</span>}
                        <Checkbox checked={viewed === 'viewed'} onCheckedChange={(isViewed) => onViewed(file.path, isViewed)} label="Viewed" className="shrink-0 text-[12.5px] text-muted" />
                    </>
                )}
            </header>
            {isOpen && (
                <div ref={body} style={isNear ? undefined : { height: Math.min(4000, (file.additions + file.deletions + 6) * LINE_HEIGHT) }}>
                    {!isNear ? (
                        <DiffSkeleton additions={file.additions} deletions={file.deletions} />
                    ) : (
                        <>
                            <DiffViewer threadId="" file={diffFile} patch={file.patch} mode={mode} inline={inline} canExpand={isReadable && isChanged} loadContent={load} isWrapped isAllShown={isAllShown} picking={{ selection: isWriting ? (spot.selection ?? null) : null, onSelect }} />
                            {!isReadable && (
                                <a href={`${pull.url}/files`} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 px-3 pb-3 text-[12.5px] text-accent-text hover:underline">
                                    See it on GitHub <ExternalLink size={12} aria-hidden />
                                </a>
                            )}
                        </>
                    )}
                </div>
            )}
            {isWriting && isPhone && <SpotEditor spot={spot} />}
        </article>
    );
});

/** A file that the pull request does not change, opened from the list of everything. */
export function UnchangedFile({ path, patch, comments, asked }: { path: string; patch: string; comments: ShownComment[]; asked?: string }) {
    const file = useMemo<ReviewFile>(() => ({ path, oldPath: null, status: 'modified', additions: 0, deletions: 0, patch }), [path, patch]);

    return <FileCard file={file} range={{ kind: 'all' }} mode="unified" isOpen onToggle={() => undefined} onViewed={() => undefined} isAllShown={undefined} threads={[]} findings={NO_FINDINGS} comments={comments} isCurrent={false} asked={asked} isChanged={false} />;
}
