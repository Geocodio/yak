import { Popover } from '@base-ui/react/popover';
import { Button, cn } from '@geocodio/console-ui';
import { Loader2, Lock, MessageSquarePlus, WifiOff } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import { SandboxWait } from '@/components/terrain/SandboxWait';
import { SpotEditor } from '@/reviews/CommentEditor';
import { useReview } from '@/reviews/ReviewContext';
import { frame as frameRoute } from '@/routes/reviews/app';
import { pagePosition, type FrameRect } from '@/threads/output/frameMessages';
import { useOutputFrame } from '@/threads/output/useOutputFrame';
import { addressFor, APP_NOTES_READY_MS, isDesktopSafari, previewReferrerPolicy, previewSandbox } from '@/threads/panels/preview/previewState';
import { SafariFallback } from '@/threads/panels/preview/SafariFallback';
import { AppNotes } from './AppNotes';
import { placeOf, shownCase } from './appRules';
import { CaseBar } from './CaseBar';
import { CaseAnswers } from './CaseOutput';
import { CannotRun, CopyState } from './CopyState';
import type { ReviewCase, ReviewCopy, Side } from './types';
import { useCaseWalk } from './useCaseWalk';
import type { ReviewApp } from './useReviewApp';

type Props = {
    app: ReviewApp;
    /** The panel stays on the page behind the other tabs, so the app keeps its place. */
    isShown: boolean;
    /** Opens the sentence or the line that a case or an answer names. */
    onOpenPlace: (place: string) => void;
    onReadCode: () => void;
    onWatchVideo?: () => void;
};

/** The "App" place of a review: the person's own running copy, opened at a case that shows the change. */
export function ReviewAppPanel({ app, isShown, onOpenPlace, onReadCode, onWatchVideo }: Props) {
    const [trouble, setTrouble] = useState<string | null>(null);
    const [lastPick, setLastPick] = useState<{ place: string } | null>(null);
    const { state, side, setSide } = app;

    if (app.load === 'failed') {
        return (
            <div className="flex min-h-0 flex-1 flex-col items-center justify-center gap-3 p-6 text-center" role="alert" data-testid="review-app-failed">
                <p className="text-[13.5px] text-body">Yak could not open your copy.</p>
                <p className="max-w-sm text-[12.5px] text-muted">{app.isOnline ? app.error : 'You are offline.'}</p>
                <Button variant="secondary" disabled={!app.isOnline} onClick={app.openCopy}>Try again</Button>
            </div>
        );
    }

    if (state === null) {
        return <SandboxWait testId="review-app-loading" title="Opening your copy" subtitle="You can read the issue and the code now." />;
    }

    if (!state.canRun) {
        return <CannotRun />;
    }

    const head = state.copies.head;
    const copy = side === 'base' ? state.copies.base : head;
    const selected = shownCase(state, copy) ?? shownCase(state, head);
    const others = state.cases.filter((row) => row.kind !== 'page');
    const show = async (row: ReviewCase, on: Side): Promise<void> => {
        // Without a copy of the old code there is nothing to wait for on that side.
        if (!(await app.choose(row, on)) && on === 'base' && state.copies.base === null) {
            setSide('head');
        }
    };
    const choose = (row: ReviewCase, on: Side): void => {
        setTrouble(null);
        // A case without a page shows both answers at once, so it runs on the branch only.
        const target = row.kind === 'page' ? on : 'head';
        setSide(target);
        void show(row, target);
    };
    const changeSide = (next: Side): void => {
        const there = next === 'base' ? state.copies.base : head;
        setSide(next);
        setTrouble(null);

        if (selected !== null && (there?.shown?.setId !== selected.setId || there.shown.key !== selected.key || there.state !== 'running')) {
            void show(selected, next);
        }
    };

    return (
        <div className="relative flex min-h-0 min-w-0 flex-1 flex-col" data-testid="review-app">
            {!app.isOnline && <Line icon={<WifiOff size={13} aria-hidden />}>You are offline. The app does not answer until you are back.</Line>}
            {app.error !== null && <Line>{app.error}</Line>}
            {head?.hasNewCommits === true && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-hair bg-info-soft px-3 py-2 text-[12.5px] text-body" role="status" data-testid="review-copy-new-commits">
                    <span className="min-w-48 flex-1">This pull request has new commits. Your copy still runs the old ones.</span>
                    <Button variant="secondary" className="h-7" pending={app.pending === 'restart'} disabled={!app.isOnline} onClick={() => { setSide('head'); app.restart(); }}>Update my copy</Button>
                </div>
            )}
            {head !== null && (head.state !== 'failed' || others.length > 0) && head.code !== 'refused' && head.code !== 'closed' && head.code !== 'no_recipe' && (
                <CaseBar app={app} selected={selected} side={side} hasTrouble={trouble !== null || copy?.shown?.status === 'failed'} onChoose={(row) => choose(row, side)} onOpenPlace={onOpenPlace} onWatchVideo={onWatchVideo} />
            )}
            {side === 'base' && copy?.state !== 'running' && (
                <div className="flex shrink-0 border-b border-hair bg-panel px-3 py-2">
                    <SideSwitch side={side} hasCase={selected !== null} isBusy={app.pending === 'choose'} onSide={changeSide} />
                </div>
            )}
            {copy === null && side === 'base'
                ? <Setting name={selected?.name ?? null} />
                : copy?.state !== 'running'
                  ? <NotRunning app={app} copy={copy} side={side} others={others} onReadCode={onReadCode} />
                  : selected !== null && selected.kind !== 'page'
                    ? <CheckView copy={copy} row={selected} notes={state.picking.notes} />
                    : <AppView key={side} app={app} copy={copy} row={selected} side={side} isShown={isShown} onSide={changeSide} onPicked={setLastPick} trouble={trouble} onTrouble={setTrouble} onAgain={() => selected !== null && choose(selected, side)} />}
            <AppNotes lastPick={lastPick} />
        </div>
    );
}

/** "Before" is a second copy that opens at the same case, so it needs one. */
function SideSwitch({ side, hasCase, isBusy, onSide }: { side: Side; hasCase: boolean; isBusy: boolean; onSide: (side: Side) => void }) {
    return (
        <span className="inline-flex shrink-0" title={hasCase ? undefined : 'Pick a case to see it before this change'}>
            <Segmented label="Before or after this change" value={side} options={[{ value: 'base', label: 'Before', disabled: !hasCase }, { value: 'head', label: 'After' }]} onChange={onSide} disabled={isBusy} />
        </span>
    );
}

function Line({ icon, children }: { icon?: React.ReactNode; children: React.ReactNode }) {
    return <p className="flex shrink-0 items-center gap-2 border-b border-hair bg-panel px-3 py-2 text-[12.5px] text-body" role="alert">{icon}{children}</p>;
}

function Setting({ name }: { name: string | null }) {
    return (
        <div className="flex min-h-0 flex-1 items-center justify-center gap-2 p-6 text-[13px] text-muted" role="status" data-testid="review-case-setting">
            <Loader2 size={14} className="animate-spin motion-reduce:animate-none" aria-hidden />
            {name === null ? 'Yak opens the app' : `Yak sets up "${name}"`}
        </div>
    );
}

/** The copy does not run. Checks that need no app are still worth reading, so they come below. */
function NotRunning({ app, copy, side, others, onReadCode }: { app: ReviewApp; copy: ReviewCopy | null; side: Side; others: ReviewCase[]; onReadCode: () => void }) {
    const { picking } = app.state!;
    const isWithoutApp = copy?.state === 'failed' && ['no_recipe', 'start_failed', 'too_slow'].includes(copy.code ?? '');

    if (!isWithoutApp || side === 'base') {
        return <CopyState app={app} copy={copy} isBase={side === 'base'} />;
    }

    if (others.length === 0) {
        return (
            <div className="flex min-h-0 flex-1 flex-col justify-center overflow-auto">
                <CopyState app={app} copy={copy} isCompact />
                {copy.code === 'no_recipe' && picking.state !== 'ready' && (
                    <p className="px-6 pb-6 text-center text-[12.5px] break-words text-muted" role="status">
                        {picking.state === 'failed' ? `Yak found no other way to check this change. ${picking.error ?? ''}` : 'Yak looks for another way to check this change, such as its build and its tests.'}
                    </p>
                )}
            </div>
        );
    }

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-5 overflow-auto p-5" data-testid="review-other-checks">
            <div>
                <h2 className="text-[15px] font-semibold text-body">Yak cannot run this app{copy.code === 'no_recipe' ? ' yet' : ''}</h2>
                <p className="mt-0.5 text-[13px] text-muted">It checked this branch another way instead.</p>
            </div>
            {others.map((row) => (
                <div key={`${row.setId}:${row.key}`} className="flex flex-col gap-1.5">
                    <h3 className="text-[13.5px] font-semibold text-body">{row.name}</h3>
                    <p className="text-[12.5px] text-muted">{row.reason}</p>
                    <CaseAnswers row={row} live={null} />
                </div>
            ))}
            <Notes notes={picking.notes} />
            <div><Button variant="secondary" onClick={onReadCode}>Read the code</Button></div>
            <CopyState app={app} copy={copy} isCompact />
        </div>
    );
}

/** What the cases do not show, in Yak's words. */
function Notes({ notes }: { notes: string[] }) {
    return (
        <>
            {notes.map((note) => (
                <p key={note} className="flex items-start gap-2 text-[13px] text-body"><span className="mt-1.5 size-2 shrink-0 rounded-pill bg-warn" aria-hidden />{note}</p>
            ))}
        </>
    );
}

function CheckView({ copy, row, notes }: { copy: ReviewCopy; row: ReviewCase; notes: string[] }) {
    const shown = copy.shown;

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-4 overflow-auto p-4" data-testid="review-check">
            {shown?.status === 'setting' && <p className="flex items-center gap-2 text-[12.5px] text-muted" role="status"><Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden />Yak runs this in your copy. Below is what it saw before.</p>}
            {shown?.status === 'failed' && <p className="text-[12.5px] break-words text-body" role="alert">This did not work in your copy. <span className="text-muted">{shown.error}</span></p>}
            <CaseAnswers row={row} live={shown?.status === 'ready' ? shown.answer : null} />
            <Notes notes={notes} />
        </div>
    );
}

type AppViewProps = {
    app: ReviewApp;
    copy: ReviewCopy;
    row: ReviewCase | null;
    side: Side;
    isShown: boolean;
    onSide: (side: Side) => void;
    /** The person picked this place to ask or comment. */
    onPicked: (picked: { place: string }) => void;
    trouble: string | null;
    onTrouble: (error: string | null) => void;
    onAgain: () => void;
};

/** The app in a frame. The first address signs the person in; after that the page is theirs. */
function AppView({ app, copy, row, side, isShown, onSide, onPicked, trouble, onTrouble, onAgain }: AppViewProps) {
    const shown = row === null ? null : copy.shown;
    const run = shown?.run ?? 'home';
    const [goneTo, setGoneTo] = useState<{ run: string; path: string } | null>(null);
    const [frameElement, setFrameElement] = useState<HTMLIFrameElement | null>(null);
    const [isAsking, setIsAsking] = useState(false);
    const [picked, setPicked] = useState<{ place: string; rect: FrameRect } | null>(null);
    const { spot, openSpot, closeSpot, headSha, isPhone } = useReview();
    const [isLate, setIsLate] = useState(false);
    const [mark, setMark] = useState<HTMLElement | null>(null);
    const askButton = useRef<HTMLButtonElement>(null);
    const origin = `https://${copy.host}`;
    const first = frameRoute.url({ repoSlug: app.repoSlug, number: app.number }, { query: { side, path: shown?.page ?? '/', case: shown?.run } });
    const src = goneTo?.run === run ? addressFor(origin, goneTo.path) : first;
    const frame = useOutputFrame(frameElement, src, origin);
    const { setMode, onPick, onKey, isReady } = frame;
    const openPath = useCallback((path: string) => setGoneTo({ run, path }), [run]);
    const walk = useCaseWalk(frame, shown, openPath);
    const isSetting = shown?.status === 'setting';
    const isWalking = shown?.status === 'ready' && !walk.isDone && walk.error === null && isReady && shown.steps.length > 0;

    useEffect(() => {
        if (walk.error !== null) {
            onTrouble(walk.error);
        }
    }, [walk.error, onTrouble]);

    useEffect(() => {
        setIsLate(false);

        if (isReady || isSetting) {
            return undefined;
        }

        const timer = setTimeout(() => setIsLate(true), APP_NOTES_READY_MS);

        return () => clearTimeout(timer);
    }, [src, isReady, isSetting]);

    useEffect(() => {
        setMode(isAsking);
    }, [isAsking, setMode]);

    useEffect(() => {
        const stopPick = onPick(({ anchor, rect }) => {
            setIsAsking(false);
            const place = placeOf(anchor);
            setPicked({ place, rect });
            onPicked({ place });
            openSpot({ place, startLine: null, quote: anchor.text.slice(0, 1000) || null, headSha, isKept: true, textKey: place });
        });
        const stopKey = onKey((key) => key === 'Escape' && setIsAsking(false));

        return () => {
            stopPick();
            stopKey();
        };
    }, [onPick, onKey, onPicked, openSpot, headSha]);

    // The page has one editor. It is here while its place is the one that was picked in this frame.
    const isWriting = isShown && picked !== null && spot?.place === picked.place;

    const error = shown?.status === 'failed' ? (shown.error ?? 'The case did not work.') : trouble;
    const rect = isWriting ? picked.rect : isAsking ? frame.hover : null;

    return (
        <div className="@container flex min-h-0 flex-1 flex-col" onKeyDown={(event) => event.key === 'Escape' && setIsAsking(false)}>
            <div className="flex shrink-0 items-center gap-2 border-b border-hair bg-panel px-3 py-2">
                <SideSwitch side={side} hasCase={row !== null} isBusy={app.pending === 'choose'} onSide={onSide} />
                <div className="hidden h-8 min-w-0 flex-1 items-center gap-2 rounded-control border border-hair bg-panel-2 px-2.5 font-mono text-[12px] text-muted @min-[30rem]:flex" title={`${copy.host}${frame.location ?? shown?.page ?? '/'}`} data-testid="review-app-address">
                    <Lock size={12} className="shrink-0" aria-hidden />
                    <span className="truncate">{frame.location ?? shown?.page ?? '/'}</span>
                </div>
                <button
                    ref={askButton}
                    type="button"
                    aria-pressed={isAsking}
                    disabled={!isReady}
                    title={isReady ? 'Pick a place in the app, then ask Yak about it' : 'The page is not ready for questions'}
                    onClick={() => setIsAsking(!isAsking)}
                    className={cn('ml-auto inline-flex h-8 shrink-0 cursor-pointer items-center gap-1.5 rounded-control border px-2.5 text-[12.5px] font-medium whitespace-nowrap transition-colors duration-150 disabled:cursor-default disabled:opacity-50 motion-reduce:transition-none max-sm:h-10', isAsking ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2')}
                    data-testid="review-app-ask"
                >
                    <MessageSquarePlus size={14} aria-hidden />
                    {isAsking ? 'Pick a place' : 'Ask in the app'}
                </button>
            </div>
            {error !== null && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-hair bg-warn-soft px-3 py-2 text-[12.5px] text-body" role="alert" data-testid="review-case-trouble">
                    <span className="size-2 shrink-0 rounded-pill bg-warn" aria-hidden />
                    <span className="min-w-48 flex-1 break-words">The case did not work out in your copy. <span className="text-muted">{error}</span></span>
                    <Button variant="secondary" className="h-7" disabled={!app.isOnline} pending={app.pending === 'choose'} onClick={onAgain}>Set it up again</Button>
                </div>
            )}
            {isWalking && <p className="flex shrink-0 items-center gap-2 border-b border-hair bg-panel px-3 py-1.5 text-[12px] text-muted" role="status"><Loader2 size={12} className="animate-spin motion-reduce:animate-none" aria-hidden />Yak brings you to the right place</p>}
            {isSetting ? (
                <Setting name={row?.name ?? null} />
            ) : isDesktopSafari(navigator.userAgent) ? (
                <SafariFallback url={first} host={null} />
            ) : (
                <div className="relative min-h-0 flex-1 overflow-hidden bg-white">
                    <iframe key={src} ref={setFrameElement} src={src} name="yak-preview" title={side === 'base' ? 'The app before this change' : 'Your copy of the app'} sandbox={previewSandbox} referrerPolicy={previewReferrerPolicy} className="size-full border-0 bg-white" data-testid="review-app-frame" />
                    {rect !== null && <span ref={setMark} tabIndex={-1} className="pointer-events-none absolute rounded-[4px] outline-2 outline-accent" style={{ ...pagePosition(rect, frame.scroll), width: rect.width, height: rect.height }} aria-hidden />}
                    {isLate && !isReady && <p className="absolute inset-x-3 bottom-3 rounded-card border border-hair bg-panel px-3 py-2 text-[12.5px] text-muted shadow-overlay" role="status">The page did not say that it is ready. You can use it, but Yak cannot bring you to the right place or take a question here.</p>}
                </div>
            )}
            {isWriting && (isPhone ? <SpotEditor spot={spot!} /> : mark !== null && (
                <Popover.Root open onOpenChange={(isOpen) => !isOpen && closeSpot()}>
                    <Popover.Portal>
                        <Popover.Positioner anchor={mark} side="bottom" align="start" sideOffset={6} collisionPadding={12} className="z-50">
                            <Popover.Popup finalFocus={askButton} aria-label="Ask or comment on this place in the app" className="ui-popup max-h-[var(--available-height)] w-[24rem] max-w-[calc(100vw-1.5rem)] overflow-y-auto outline-none">
                                <SpotEditor spot={spot!} />
                            </Popover.Popup>
                        </Popover.Positioner>
                    </Popover.Portal>
                </Popover.Root>
            ))}
        </div>
    );
}
