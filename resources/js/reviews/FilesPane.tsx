import { Button, Checkbox, EmptyState, IconButton, Menu, Sheet, Spinner, cn, type MenuItemSpec } from '@geocodio/console-ui';
import { CheckCheck, ChevronDown, CircleAlert, FolderTree, GitCommitHorizontal, Minimize2 } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode, type Ref } from 'react';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { keycapsFor } from '@/commandPalette/shortcuts';
import type { PaletteAction } from '@/commandPalette/types';
import { formatAgoLong } from '@/lib/format';
import { useElementWidth } from '@/lib/useElementWidth';
import { DiffSkeleton } from '@/threads/panels/changes/DiffSkeleton';
import { ViewedProgress } from '@/threads/panels/changes/ViewedProgress';
import type { ReviewCommit, ReviewThread, YakFinding } from '@/types/review-page';
import type { ShownComment } from './draftChanges';
import { FileCard, UnchangedFile } from './FileCard';
import { sectionsOf } from './fileGroups';
import { FileTree, type GroupBy } from './FileTree';
import { parsePlace } from './place';
import { useQuestions } from './questions/context';
import { nextUnviewed, rangeLabel, type Range } from './ranges';
import { loadFile, wholeFilePatch, type ShownFiles } from './reviewFiles';
import { useReview } from './ReviewContext';
import { keep } from './useReviewDraft';

/** Below this width the list of files is a sheet, so the code keeps its room. */
const WIDE_PANE = 700;

function useChoice<Choice extends string>(key: string, choices: readonly Choice[]): [Choice, (choice: Choice) => void] {
    const [choice, setChoice] = useState<Choice>(() => {
        try {
            const stored = localStorage.getItem(key);

            return choices.find((one) => one === stored) ?? choices[0];
        } catch {
            return choices[0];
        }
    });

    return [choice, useCallback((next: Choice) => {
        setChoice(next);
        keep(key, next);
    }, [key])];
}

function byPath<Item>(items: Item[], pathOf: (item: Item) => string | null): Map<string, Item[]> {
    const found = new Map<string, Item[]>();
    items.forEach((item) => {
        const path = pathOf(item);
        if (path !== null) {
            found.set(path, [...(found.get(path) ?? []), item]);
        }
    });

    return found;
}

const NO_THREADS: ReviewThread[] = [];
const NO_FINDINGS: YakFinding[] = [];
const NO_COMMENTS: ShownComment[] = [];
const NO_ACTIONS: PaletteAction[] = [];

const commitsLabel = (count: number | null): string => (count === null ? '' : `, ${count} ${count === 1 ? 'commit' : 'commits'}`);

function CommitMenu({ commits, range, since, onRange, buttonRef }: { commits: ReviewCommit[]; range: Range; since: Extract<Range, { kind: 'since' }> | null; onRange: (range: Range) => void; buttonRef: Ref<HTMLButtonElement> }) {
    const newestFirst = [...commits].reverse();
    const items: MenuItemSpec[] = [
        ...(since === null ? [] : [{ key: 'since', label: `Since your review${commitsLabel(since.commits)}`, checked: range.kind === 'since', onSelect: () => onRange(since) }]),
        { key: 'all', label: 'All changes', checked: range.kind === 'all', onSelect: () => onRange({ kind: 'all' }) },
        ...newestFirst.map((commit, index) => ({ key: commit.sha, label: `${commit.title}, ${formatAgoLong(commit.at)}`, dividerAbove: index === 0, disabled: commit.parentSha === null, checked: range.kind === 'commit' && range.commit.sha === commit.sha, onSelect: () => onRange({ kind: 'commit', commit }) })),
    ];

    return (
        <Menu
            ref={buttonRef}
            trigger={<span className="flex min-w-0 items-center gap-1.5"><GitCommitHorizontal size={14} aria-hidden className="shrink-0" /><span className="truncate">{rangeLabel(range)}</span><ChevronDown size={12} aria-hidden className="shrink-0" /></span>}
            aria-label={`Commits: ${rangeLabel(range)}`}
            className="h-8 max-w-52 min-w-0 cursor-pointer rounded-control px-2 text-[12.5px] font-medium text-muted hover:bg-panel-2 hover:text-body"
            popupClassName="max-h-[60vh] max-w-[22rem] overflow-y-auto"
            align="end"
            items={items}
            data-testid="review-commits"
        />
    );
}

type Props = {
    /** False while another tab covers the files: their keys do nothing then. */
    isShown: boolean;
    shown: ShownFiles;
    range: Range;
    since: Extract<Range, { kind: 'since' }> | null;
    onRange: (range: Range) => void;
    /** Goes up with each pick of a range, also from outside the files. */
    rangePicks: number;
    findings: YakFinding[];
    isFull: boolean;
    onFull: (isFull: boolean) => void;
    /** The line to bring into view, from another part of the page. */
    target: { path: string; line: number | null; key: number } | null;
    isOnline: boolean;
    onToggleComments: () => void;
    /** Puts "Next file" in the bar at the bottom of a phone. */
    nextRef: { current: (() => void) | null };
};

const jumped = new WeakSet<object>();

/** Brings a file, or a line of it, into view. A diff gets its height only when it is drawn, so this looks until it stands still. */
function reveal(scroller: HTMLElement, path: string, line: number | null): () => void {
    let frames = 0;
    let request = 0;
    const step = () => {
        const card = scroller.querySelector<HTMLElement>(`[data-review-file="${CSS.escape(path)}"]`);
        const row = line === null ? null : card?.querySelector<HTMLElement>(`[data-testid="diff-line-new-${line}"]`);
        (row ?? card)?.scrollIntoView({ block: row ? 'center' : 'start' });
        frames += 1;
        if (frames < 20) {
            request = requestAnimationFrame(step);
        }
    };
    step();
    const stop = () => cancelAnimationFrame(request);
    // The person scrolls on: the page stops pulling.
    scroller.addEventListener('wheel', stop, { once: true, passive: true });
    scroller.addEventListener('touchmove', stop, { once: true, passive: true });

    return stop;
}

export function FilesPane({ isShown, shown, range, rangePicks, since, onRange, findings, isFull, onFull, target, isOnline, onToggleComments, nextRef }: Props) {
    const { address, pull, draft, headSha, isPhone, areCommentsShown, closeSpot } = useReview();
    const { files } = shown;
    const [paneRef, width] = useElementWidth<HTMLDivElement>();
    const isWide = !isPhone && width !== null && width >= WIDE_PANE;
    const [chosenMode, setMode] = useChoice('yak:review-diff-mode', ['unified', 'split'] as const);
    const mode = isPhone ? 'unified' : chosenMode;
    const [groupBy, setGroupBy] = useChoice<GroupBy>('yak:review-group-by', ['purpose', 'folder'] as const);
    const [opened, setOpened] = useState<Map<string, boolean>>(new Map());
    const [current, setCurrent] = useState<string | null>(null);
    const [isTreeOpen, setIsTreeOpen] = useState(false);
    const [isAllShown, setIsAllShown] = useState<boolean | undefined>(undefined);
    const [other, setOther] = useState<{ path: string; patch: string | null; error: string | null } | null>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const filter = useRef<HTMLInputElement>(null);
    const commitButton = useRef<HTMLButtonElement>(null);
    const stopReveal = useRef<(() => void) | null>(null);

    const sections = useMemo(() => sectionsOf(files ?? [], groupBy), [files, groupBy]);
    const paths = useMemo(() => sections.flatMap((section) => section.files.map(({ path }) => path)), [sections]);
    const threads = useMemo(() => byPath(pull.threads, ({ path }) => path), [pull.threads]);
    const openFindings = useMemo(() => byPath(findings.filter(({ isOpen }) => isOpen), ({ file }) => file), [findings]);
    const marked = useMemo(() => new Set(openFindings.keys()), [openFindings]);
    const comments = useMemo(() => byPath(draft.comments, ({ place }) => {
        const parsed = parsePlace(place);

        return parsed.kind === 'code' ? parsed.path : null;
    }), [draft.comments]);
    const { shownPlaces } = useQuestions();
    const asked = useMemo(() => byPath(shownPlaces, (place) => {
        const parsed = parsePlace(place);

        return parsed.kind === 'code' ? parsed.path : null;
    }), [shownPlaces]);
    const viewed = draft.viewed;
    const isViewed = useCallback((path: string) => viewed[path] === 'viewed', [viewed]);
    const viewedCount = paths.filter(isViewed).length;
    const left = paths.length - viewedCount;

    const goTo = useCallback((path: string, line: number | null = null) => {
        setOther(null);
        setCurrent(path);
        setIsTreeOpen(false);
        setOpened((now) => new Map(now).set(path, true));
        stopReveal.current?.();
        // The card opens and the sheet closes first.
        requestAnimationFrame(() => {
            if (scroller.current !== null) {
                stopReveal.current = reveal(scroller.current, path, line);
            }
        });
    }, []);

    useEffect(() => () => stopReveal.current?.(), []);

    /** The file a person looks at: the one they went to while any of it shows, else the first one on screen. */
    const lookedAt = useCallback((): string | null => {
        const window = scroller.current?.getBoundingClientRect();

        if (window === undefined) {
            return null;
        }

        const onScreen = [...(scroller.current?.querySelectorAll<HTMLElement>('[data-review-file]') ?? [])].filter((card) => {
            const box = card.getBoundingClientRect();

            return box.bottom > window.top + 60 && box.top < window.bottom;
        }).map((card) => card.dataset.reviewFile ?? '');

        return current !== null && onScreen.includes(current) ? current : (onScreen[0] ?? null);
    }, [current]);

    const setViewed = useCallback((path: string, isNowViewed: boolean) => {
        draft.setViewed([path], isNowViewed);
        setOpened((now) => new Map(now).set(path, !isNowViewed));
        setCurrent(path);
        const card = scroller.current?.querySelector<HTMLElement>(`[data-review-file="${CSS.escape(path)}"]`);
        // A file that closes above the window would pull the next ones out of view.
        if (isNowViewed && card && scroller.current && card.getBoundingClientRect().top < scroller.current.getBoundingClientRect().top) {
            requestAnimationFrame(() => card.scrollIntoView({ block: 'start' }));
        }
    }, [draft]);

    const toggle = useCallback((path: string, isOpen: boolean) => {
        setOpened((now) => new Map(now).set(path, isOpen));
        setCurrent(path);
    }, []);

    const next = useMemo(() => nextUnviewed(paths, isViewed, current), [paths, isViewed, current]);
    const goNext = useCallback(() => {
        const path = nextUnviewed(paths, isViewed, lookedAt());
        if (path !== null) {
            goTo(path);
        }
    }, [paths, isViewed, lookedAt, goTo]);

    useEffect(() => {
        nextRef.current = left > 0 ? goNext : null;

        return () => {
            nextRef.current = null;
        };
    }, [nextRef, goNext, left]);

    const showOther = useCallback((path: string, line: number | null = null) => {
        setIsTreeOpen(false);
        closeSpot();
        setCurrent(path);
        setOther({ path, patch: null, error: null });
        loadFile(address, headSha, path)
            .then((content) => {
                setOther((now) => (now?.path === path ? { path, patch: wholeFilePatch(content), error: null } : now));
                // The card is there one frame after its text. When the person went on meanwhile, no such card shows.
                requestAnimationFrame(() => {
                    if (line !== null && scroller.current !== null) {
                        stopReveal.current?.();
                        stopReveal.current = reveal(scroller.current, path, line);
                    }
                });
            })
            .catch((error: Error) => setOther((now) => (now?.path === path ? { path, patch: null, error: error.message } : now)));
    }, [address, headSha, closeSpot]);

    // A file from outside the changes belongs to no commit, so a pick of what to show closes it. Before the jump
    // below, which can open such a file after a pick.
    useEffect(() => setOther(null), [rangePicks]);

    useEffect(() => {
        // Each jump happens once: another commit reads the files again, and must not jump back.
        if (target === null || files === null || jumped.has(target)) {
            return;
        }

        jumped.add(target);

        if (files.some(({ path }) => path === target.path)) {
            goTo(target.path, target.line);
        } else {
            showOther(target.path, target.line);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- a new target, or the first files, not every change of the files
    }, [target?.key, files === null]);

    const findFile = useCallback(() => {
        if (isWide) {
            filter.current?.focus();

            return;
        }

        setIsTreeOpen(true);
        // In the sheet the field is there after it opened.
        requestAnimationFrame(() => requestAnimationFrame(() => filter.current?.focus()));
    }, [isWide]);

    const actions = useMemo((): PaletteAction[] => [
        { id: 'review-find-file', label: 'Find a changed file', keywords: ['filter', 'search'], shortcut: 'findChangedFile', run: findFile },
        { id: 'review-find-file-letter', label: 'Go to the list of files', keywords: ['tree'], shortcut: 'findChangedFileByLetter', run: findFile },
        { id: 'review-filter-files', label: 'Filter changed files', keywords: ['search'], shortcut: 'filterChangedFiles', run: findFile },
        { id: 'review-view-file', label: 'Mark the file as viewed', keywords: ['done', 'read'], shortcut: 'viewFile', run: () => {
            const path = lookedAt();
            if (path !== null && other === null) {
                setViewed(path, !isViewed(path));
            }
        } },
        { id: 'review-next-file', label: 'Next file', keywords: ['unviewed'], shortcut: 'nextFile', run: goNext },
        { id: 'review-split', label: mode === 'split' ? 'Show the diff unified' : 'Show the diff split', keywords: ['side by side'], shortcut: 'toggleSplitDiff', run: () => setMode(mode === 'split' ? 'unified' : 'split') },
        { id: 'review-unchanged', label: isAllShown === true ? 'Hide all unchanged code' : 'Show all unchanged code', keywords: ['expand', 'context'], shortcut: 'toggleUnchangedCode', run: () => setIsAllShown((now) => now !== true) },
        { id: 'review-comments', label: areCommentsShown ? 'Hide comments' : 'Show comments', keywords: ['findings'], shortcut: 'toggleComments', run: onToggleComments },
        { id: 'review-pick-commits', label: 'Pick commits', keywords: ['since', 'range'], shortcut: 'pickCommits', run: () => commitButton.current?.click() },
    ], [findFile, lookedAt, other, setViewed, isViewed, goNext, mode, setMode, isAllShown, areCommentsShown, onToggleComments]);
    useCommandPaletteActions('Review files', isShown ? actions : NO_ACTIONS);

    const tree = <FileTree sections={sections} marked={marked} current={other?.path ?? current} onPick={goTo} onPickAny={showOther} groupBy={groupBy} onGroupBy={setGroupBy} filterRef={filter} />;
    const isOnGitHub = isOnline && draft.waiting === 0 && draft.refused === 0;
    const entrance = useContentEntrance(files === null && !shown.isFailed);
    let body: ReactNode;

    if (other !== null) {
        body = (
            <div className="p-3">
                <div className="mb-3 flex items-center gap-3 text-[12.5px] text-muted">
                    <span className="min-w-0 flex-1">This pull request does not change this file.</span>
                    <Button onClick={() => { closeSpot(); setOther(null); }}>Back to the changes</Button>
                </div>
                {other.patch !== null ? (
                    <UnchangedFile path={other.path} patch={other.patch} comments={comments.get(other.path) ?? NO_COMMENTS} asked={asked.get(other.path)?.join('\n')} />
                ) : other.error !== null ? (
                    <EmptyState title="The file did not open" body={other.error} action={<Button onClick={() => showOther(other.path)}>Try again</Button>} />
                ) : (
                    <div role="status" aria-label="Loading the file"><DiffSkeleton additions={0} deletions={0} rows={14} /></div>
                )}
            </div>
        );
    } else if (files === null) {
        body = shown.isFailed ? (
            <EmptyState title="The files did not load" body="GitHub did not answer. Your review is still here." action={<Button onClick={shown.retry}>Try again</Button>} />
        ) : (
            <div role="status" aria-label="Loading the files" className="flex flex-col gap-3 p-3">
                {[8, 5, 9].map((rows) => <div key={rows} className="rounded-card border border-hair bg-panel"><DiffSkeleton additions={rows} deletions={2} rows={rows} /></div>)}
            </div>
        );
    } else if (files.length === 0) {
        body = <EmptyState title="No files changed" body={range.kind === 'since' ? 'The new commits change nothing in the files of this pull request.' : range.kind === 'commit' ? 'This commit changes no files.' : 'The branch is the same as the base branch.'} action={range.kind === 'all' ? undefined : <Button onClick={() => onRange({ kind: 'all' })}>Show everything</Button>} />;
    } else {
        body = (
            <div className={cn('p-3', entrance)}>
                {sections.map((section) => {
                    const inSection = section.files.map(({ path }) => path);
                    const seen = inSection.filter(isViewed).length;

                    return (
                        <section key={section.key} aria-label={section.label ?? 'All files'}>
                            {section.label !== null && (
                                <header className="flex h-9 items-center gap-2 px-0.5 text-[13px]">
                                    <h2 className="m-0 text-[13px] font-semibold">{section.label}</h2>
                                    <span className="text-[12px] text-muted">{inSection.length} {inSection.length === 1 ? 'file' : 'files'}</span>
                                    <Checkbox className="ml-auto text-[12.5px] text-muted" checked={seen === inSection.length ? true : seen === 0 ? false : 'indeterminate'} onCheckedChange={() => { draft.setViewed(inSection, seen < inSection.length); setOpened((now) => new Map([...now, ...inSection.map((path) => [path, seen === inSection.length] as const)])); }} label="All viewed" />
                                </header>
                            )}
                            {section.files.map((file) => (
                                <FileCard
                                    key={`${file.path}:${range.kind === 'commit' ? range.commit.sha : range.kind}`}
                                    file={file}
                                    range={shown.isRewritten ? ALL : range}
                                    mode={mode}
                                    isOpen={opened.get(file.path) ?? !isViewed(file.path)}
                                    onToggle={toggle}
                                    onViewed={setViewed}
                                    isAllShown={isAllShown}
                                    threads={threads.get(file.path) ?? NO_THREADS}
                                    findings={openFindings.get(file.path) ?? NO_FINDINGS}
                                    comments={comments.get(file.path) ?? NO_COMMENTS}
                                    isCurrent={file.path === current}
                                    asked={asked.get(file.path)?.join('\n')}
                                />
                            ))}
                        </section>
                    );
                })}
            </div>
        );
    }

    return (
        <section ref={paneRef} className={cn('@container flex min-h-0 min-w-0 flex-1 flex-col', isFull && 'fixed inset-0 z-30 bg-app pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)]')} aria-label="Files" data-testid="review-files">
            <div className="flex min-h-[45px] shrink-0 items-center gap-x-3 border-b border-hair px-3 max-lg:min-h-14">
                {!isWide && (
                    <IconButton label="List of files" onClick={() => setIsTreeOpen(true)}>
                        <FolderTree size={15} aria-hidden />
                    </IconButton>
                )}
                <ViewedProgress viewed={viewedCount} total={paths.length} />
                {draft.viewedError === null && !isPhone && files !== null && (
                    <span className="flex min-w-0 items-center gap-1.5 text-[12px] whitespace-nowrap text-muted @max-[44rem]:hidden" data-testid="review-viewed-state">
                        {isOnGitHub ? <CheckCheck size={13} aria-hidden /> : isOnline ? <Spinner size="sm" /> : null}
                        {isOnGitHub ? 'Same as on GitHub' : isOnline ? 'Saving' : 'Saved in this browser'}
                    </span>
                )}
                <div className="ml-auto flex min-w-0 items-center gap-2">
                    <CommitMenu commits={pull.commits} range={range} since={since} onRange={onRange} buttonRef={commitButton} />
                    {!isPhone && (
                        <div role="group" aria-label="How the diff shows" className="grid @max-[27rem]:hidden shrink-0 grid-cols-2 gap-0.5 rounded-control bg-panel-2 p-0.5">
                            {(['unified', 'split'] as const).map((key) => (
                                <button key={key} type="button" aria-pressed={mode === key} onClick={() => setMode(key)} className={cn('h-7 cursor-pointer rounded-[6px] px-2.5 text-[12.5px] capitalize', mode === key ? 'bg-panel font-semibold shadow-sm' : 'text-muted hover:text-body')}>
                                    {key}
                                </button>
                            ))}
                        </div>
                    )}
                    {isFull && (
                        <IconButton label="Leave the full window" onClick={() => onFull(false)}>
                            <Minimize2 size={14} aria-hidden />
                        </IconButton>
                    )}
                </div>
            </div>
            {draft.viewedError !== null && (
                <div role="alert" className="flex shrink-0 flex-wrap items-center gap-3 border-b border-hair bg-fail-soft px-4 py-2 text-[12.5px]">
                    <CircleAlert size={14} aria-hidden className="shrink-0 text-fail" />
                    <span className="min-w-0 flex-1">GitHub did not save which files you viewed. {draft.viewedError}</span>
                    <Button onClick={() => (draft.refused > 0 ? draft.retry() : draft.setViewed(paths.filter(isViewed).length > 0 ? paths.filter(isViewed) : paths, viewedCount > 0))}>Try again</Button>
                </div>
            )}
            {shown.isRewritten && files !== null && (
                <p role="status" className="m-0 shrink-0 border-b border-hair bg-info-soft px-4 py-2 text-[12.5px]" data-testid="review-rewritten">
                    The branch was rewritten since your review, so the commit you saw is gone. All changes show.
                </p>
            )}
            {shown.isTruncated && files !== null && (
                <div role="status" className="flex shrink-0 flex-wrap items-center gap-3 border-b border-hair bg-warn-soft px-4 py-2 text-[12.5px]" data-testid="review-truncated">
                    <span className="min-w-0 flex-1">GitHub did not list every file that changed here, so some can be missing.</span>
                    {range.kind === 'all' || shown.isRewritten ? (
                        <a href={`${pull.url}/files`} target="_blank" rel="noreferrer" className="text-accent-text hover:underline">See them on GitHub</a>
                    ) : (
                        <Button onClick={() => onRange({ kind: 'all' })}>Show everything</Button>
                    )}
                </div>
            )}
            <div className="flex min-h-0 flex-1">
                {isWide && files !== null && <div className="flex w-[17.5rem] shrink-0 flex-col border-r border-hair bg-panel">{tree}</div>}
                <div ref={scroller} className="relative min-w-0 flex-1 overflow-y-auto overscroll-contain" data-review-scroller data-testid="review-diffs">
                    {body}
                </div>
            </div>
            {!isPhone && other === null && files !== null && files.length > 0 && (
                <div className="flex h-11 shrink-0 items-center gap-3 border-t border-hair bg-panel px-4 text-[12.5px] text-muted">
                    <span className="tnum">{left === 0 ? 'You viewed every file' : `${left} of ${paths.length} ${paths.length === 1 ? 'file' : 'files'} left`}</span>
                    {next !== null && (
                        <Button className="ml-auto" onClick={goNext}>
                            Next file <kbd className="ml-1 font-mono text-[11px] text-muted">{keycapsFor('nextFile', false).join('')}</kbd>
                        </Button>
                    )}
                </div>
            )}
            {!isWide && (
                <Sheet open={isTreeOpen} onOpenChange={setIsTreeOpen} title="Files" side={isPhone ? 'bottom' : 'right'} width="w-[22rem]">
                    <div className="flex h-[70dvh] flex-col lg:h-full">{tree}</div>
                </Sheet>
            )}
        </section>
    );
}

const ALL: Range = { kind: 'all' };
