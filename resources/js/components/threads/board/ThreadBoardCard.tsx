import { Button, cn } from '@geocodio/console-ui';
import { usePoll } from '@inertiajs/react';
import { ChartGantt, CircleCheck, CircleDashed, CircleX, ExternalLink, LoaderCircle, Play } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { BOARD_COMMAND_EVENT } from '@/commandPalette/threadDataActions';
import { useEmbed } from '@/embed/useEmbed';
import { openPullRequests } from '@/lib/pullRequests';
import { start } from '@/routes/threads/plan';
import type { ModelFamily } from '@/types/claudeAccounts';
import type { ThreadBoard } from '@/types/redesign';
import type { ThreadEventState } from '@/types/thread-events';
import { rememberedView, rememberView, type BoardView } from './boardMemory';
import { BoardRowItem } from './BoardRowItem';
import { elapsedOf, roughDuration, wallClockOf } from './boardTime';
import { BoardTimeline } from './BoardTimeline';
import { BoardWires } from './BoardWires';
import { boardTitle, openForNewChecks, inMergeOrder, isLive, mergeFirstKey, openPullRequestsOf, orderSentence, toneOf, type BoardTone } from './boardWords';
import { useBoardAction } from './useBoardAction';
import { BOARD_PROPS } from './useBoardRefresh';
import { useNow } from './useNow';

const SEGMENT: Record<BoardTone, string> = { idle: 'bg-hair-strong', info: 'bg-info', accent: 'bg-accent', ok: 'bg-ok', fail: 'bg-fail', merged: 'bg-merged' };

/** How often the board is read again: soon while a row works, rarely while an open pull request can be merged elsewhere. */
const LIVE_POLL_MS = 5_000;
const OPEN_POLL_MS = 30_000;

function BoardPoll({ interval }: { interval: number }) {
    usePoll(interval, { only: BOARD_PROPS });

    return null;
}

const JOINT_TEST = {
    waiting: { icon: CircleDashed, tone: 'text-muted', line: 'Runs all branches together when every part is ready.' },
    running: { icon: LoaderCircle, tone: 'text-info activity-spin', line: 'Runs all branches together and records it.' },
    passed: { icon: CircleCheck, tone: 'text-ok', line: 'All branches work together.' },
    failed: { icon: CircleX, tone: 'text-fail', line: 'The branches do not work together yet.' },
} as const;
const JOINT_TEST_WORD = { waiting: 'Waiting', running: 'Running', passed: 'Passed', failed: 'Failed' } as const;

function JointTestRow({ jointTest }: { jointTest: NonNullable<ThreadBoard['jointTest']> }) {
    const { icon: Icon, tone, line } = JOINT_TEST[jointTest.state];

    return (
        <div className="grid grid-cols-[20px_18px_minmax(0,1fr)_auto] items-start gap-x-2.5 border-t border-hair px-3.5 py-2.5 @max-[34rem]:px-3" data-testid="board-joint-test" data-state={jointTest.state}>
            <span className="col-start-2 grid size-[18px] place-items-center">
                <Icon size={17} aria-hidden className={cn('shrink-0', tone)} />
            </span>
            <div className="min-w-0">
                <p className="text-[13.5px] leading-[18px] font-medium text-body">Joint test</p>
                <p className="text-[12.5px] text-muted wrap-break-word">{jointTest.summary ?? line}</p>
            </div>
            <span className={cn('inline-flex h-5 items-center rounded-pill px-2 text-[11.5px] font-medium', jointTest.state === 'passed' ? 'bg-ok-soft text-ok' : jointTest.state === 'failed' ? 'bg-fail-soft text-fail' : 'bg-panel-2 text-muted')}>{JOINT_TEST_WORD[jointTest.state]}</span>
        </div>
    );
}

type Props = {
    board: ThreadBoard;
    threadId: string;
    canDrive: boolean;
    models: ModelFamily[];
    liveChildren: ThreadEventState['children'];
    onOpenBeside?: (threadId: string) => void;
};

/** The work of a main thread as one card: a row for each part, the times, and the pull requests in the order to merge them. */
export function ThreadBoardCard({ board, threadId, canDrive, models, liveChildren, onOpenBeside }: Props) {
    const card = useRef<HTMLElement>(null);
    const embed = useEmbed();
    const rows = useMemo(() => inMergeOrder(board.rows), [board.rows]);
    const [view, setView] = useState<BoardView>(() => rememberedView(threadId) ?? { open: rows.filter((row) => row.state === 'failed' || row.publicTextChecks.length > 0).map((row) => row.key), timeline: null });
    const action = useBoardAction();
    const [blocked, setBlocked] = useState(0);
    const hasLive = rows.some(isLive) || board.jointTest?.state === 'running';
    const now = useNow(hasLive);
    const openRows = openPullRequestsOf(rows);
    const elapsed = wallClockOf(rows, now)?.total ?? elapsedOf(rows, now);
    const title = boardTitle(board);
    const order = orderSentence(board);
    const firstKey = mergeFirstKey(board);
    const isAllReady = board.readyCount === board.totalCount;
    const hasStarted = rows.some((row) => row.threadId !== null);

    useEffect(() => rememberView(threadId, view), [threadId, view]);

    // A text that waits for a person opens its row, once: a row that the person closed stays closed for the same text.
    const knownChecks = useRef(new Set(rememberedView(threadId)?.known ?? []));
    useEffect(() => {
        const { keys, known } = openForNewChecks(rows, knownChecks.current);
        const hasNewIds = known.size !== knownChecks.current.size;
        knownChecks.current = known;

        if (keys.length > 0 || hasNewIds) {
            setView((current) => ({ ...current, open: [...current.open, ...keys.filter((key) => !current.open.includes(key))], known: [...known] }));
        }
    }, [rows]);

    const toggle = (key: string) => setView((current) => ({ ...current, open: current.open.includes(key) ? current.open.filter((open) => open !== key) : [...current.open, key] }));
    const startPlan = () => action.run('start', 'post', start.url(threadId));
    const rowButtons = useCallback(() => Array.from(card.current?.querySelectorAll<HTMLButtonElement>('[data-board-row-button]') ?? []), []);

    /** Shows a row and puts the focus on it, so Enter and the arrow keys go on from there. */
    const showRow = (key: string) => {
        setView((current) => ({ ...current, open: current.open.includes(key) ? current.open : [...current.open, key] }));
        const button = rowButtons()[rows.findIndex((row) => row.key === key)];
        button?.focus({ preventScroll: true });
        button?.scrollIntoView({ block: 'nearest' });
    };

    const commands = useRef<(command: string) => void>(() => undefined);
    commands.current = (command) => {
        const buttons = rowButtons();
        const at = buttons.indexOf(document.activeElement as HTMLButtonElement);

        if (command === 'start' && board.canStart) {
            startPlan();
        } else if (command === 'show') {
            card.current?.scrollIntoView({ block: 'start' });
            buttons[0]?.focus({ preventScroll: true });
        } else if (command === 'timeline') {
            // The click of the card's own button also tells the conversation that the reader opens something here, so it stays in place.
            if (view.timeline === null) {
                card.current?.querySelector<HTMLButtonElement>('[data-testid="board-timeline-toggle"]')?.click();
            }
            // The timeline mounts with the next paint.
            requestAnimationFrame(() => card.current?.querySelector('[data-testid="board-timeline"]')?.scrollIntoView({ block: 'center' }));
        } else if (command === 'next' || command === 'previous') {
            const target = buttons[at === -1 ? (command === 'next' ? 0 : buttons.length - 1) : Math.min(buttons.length - 1, Math.max(0, at + (command === 'next' ? 1 : -1)))];
            target?.focus({ preventScroll: true });
            target?.scrollIntoView({ block: 'nearest' });
        }
    };
    useEffect(() => {
        const onCommand = (event: Event) => commands.current((event as CustomEvent<{ command: string }>).detail.command);
        window.addEventListener(BOARD_COMMAND_EVENT, onCommand);

        return () => window.removeEventListener(BOARD_COMMAND_EVENT, onCommand);
    }, []);

    const openAll = () => setBlocked(openPullRequests(openRows.flatMap((row) => (row.pullRequest === null ? [] : [row.pullRequest]))).blocked);

    return (
        <section ref={card} className="relative isolate ml-9 scroll-mt-4 rounded-[12px] border border-hair-strong bg-panel shadow-card @max-[34rem]:ml-0" aria-label={board.headline === null ? 'Sub-threads' : `Plan: ${board.headline}`} data-testid="thread-board">
            {hasLive ? <BoardPoll key="live" interval={LIVE_POLL_MS} /> : openRows.length > 0 ? <BoardPoll key="open" interval={OPEN_POLL_MS} /> : null}
            <BoardWires card={card} rows={rows} />
            <header className="flex items-center gap-2.5 px-3.5 pt-[11px] pb-2 @max-[34rem]:px-3">
                <span className="relative z-[3] grid size-6 shrink-0 place-items-center overflow-hidden rounded-[7px] bg-panel" data-board-lead>
                    <img src="/mascot-avatar.png" alt="" className="size-6" />
                </span>
                <h3 className="truncate text-[14px] font-semibold text-body" data-testid="board-title">{title}</h3>
                <span className="sr-only" role="status">{title}</span>
                {hasStarted && (
                    <span className="flex h-1 w-[92px] shrink-0 gap-0.5 @max-[34rem]:w-14" aria-hidden data-testid="board-progress">
                        {rows.map((row) => (
                            <i key={row.key} className={cn('flex-1 rounded-pill transition-colors duration-200 motion-reduce:transition-none', SEGMENT[toneOf(row.state)])} />
                        ))}
                    </span>
                )}
                <span className="ml-auto flex shrink-0 items-center gap-1.5 text-[12px] text-muted">
                    {elapsed !== null && <span className="whitespace-nowrap tabular-nums" data-testid="board-elapsed">{roughDuration(elapsed)}</span>}
                    {hasStarted && (
                        <Button variant="tertiary" className="h-7 px-2 text-[12.5px] max-sm:h-9" icon={<ChartGantt aria-hidden />} aria-expanded={view.timeline !== null} onClick={() => setView((current) => ({ ...current, timeline: current.timeline === null ? 'chart' : null }))} data-testid="board-timeline-toggle">
                            <span className="@max-[34rem]:sr-only">Timeline</span>
                        </Button>
                    )}
                </span>
            </header>
            <ol className="m-0 list-none p-0 pb-1" data-testid="board-rows">
                {rows.map((row) => (
                    <BoardRowItem
                        key={row.key}
                        row={row}
                        number={rows.length > 1 ? row.position : null}
                        isMergeFirst={row.key === firstKey}
                        isOpen={view.open.includes(row.key)}
                        onToggle={() => toggle(row.key)}
                        now={now}
                        canDrive={canDrive}
                        rootId={threadId}
                        models={models}
                        live={(row.threadId === null ? undefined : liveChildren[row.threadId]?.data) ?? null}
                        onOpenBeside={onOpenBeside}
                    />
                ))}
            </ol>
            {board.jointTest !== null && <JointTestRow jointTest={board.jointTest} />}
            {view.timeline !== null && <BoardTimeline rows={rows} now={now} isTable={view.timeline === 'table'} onTableChange={(isTable) => setView((current) => ({ ...current, timeline: isTable ? 'table' : 'chart' }))} onOpenRow={showRow} />}
            {board.isWaitingForStart && (
                <footer className="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-t border-hair px-3.5 py-2.5 text-[12.5px] text-muted @max-[34rem]:px-3">
                    {board.canStart && (
                        <Button variant="primary" className="h-7 px-3 text-[12.5px] max-sm:h-9" icon={<Play aria-hidden />} pending={action.pending === 'start'} onClick={startPlan} data-testid="board-start">
                            {rows.length === 1 ? 'Start' : `Start all ${rows.length}`}
                        </Button>
                    )}
                    <span className="min-w-0 flex-1 basis-52">{board.canStart ? 'Nothing starts before you press Start. Write a message to change the plan.' : 'The plan waits for somebody who can start it.'}</span>
                </footer>
            )}
            {openRows.length > 1 && (
                <footer className="flex flex-wrap items-center gap-x-2.5 gap-y-2 border-t border-hair px-3.5 py-2.5 text-[12.5px] text-muted @max-[34rem]:px-3">
                    {embed === null && (
                        <Button variant={isAllReady ? 'primary' : 'secondary'} className="h-7 px-3 text-[12.5px] max-sm:h-9" icon={<ExternalLink aria-hidden />} onClick={openAll} data-testid="board-open-all">
                            Open all {openRows.length} in GitHub
                        </Button>
                    )}
                    {order !== null && <span className="min-w-0 flex-1 basis-52" data-testid="board-order">{order}</span>}
                    {blocked > 0 && (
                        <p className="basis-full" role="status" data-testid="board-blocked">
                            Your browser blocked {blocked} of the tabs. Allow pop-ups for this page, or open them from the rows.
                        </p>
                    )}
                </footer>
            )}
            {action.error !== null && (
                <p className="border-t border-hair px-3.5 py-2 text-[12.5px] text-fail" role="alert" data-testid="board-error">
                    {action.error}
                </p>
            )}
        </section>
    );
}
