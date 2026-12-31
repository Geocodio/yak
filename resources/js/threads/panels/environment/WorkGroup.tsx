import { Button, ConfirmDialog, Menu, toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Gauge, MoreHorizontal, OctagonX, Plus } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { Fold } from '@/components/Fold';
import { THREAD_GROUP, stackActions } from '@/commandPalette/threadPageActions';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { inMergeOrder, stateWord } from '@/components/threads/board/boardWords';
import { PullRequestNumber } from '@/components/threads/board/PullRequestNumber';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { readableName } from '@/components/threads/conversation/stackLine';
import { drop, split, stop, takeOver } from '@/routes/threads/stack';
import { useOpenSubThread } from '@/threads/dock/SubThreadPanel';
import type { PanelProps } from '@/threads/panels';
import { AwakeLimitEditor, useAwakeLimit } from '@/threads/panels/stack/AwakeLimit';
import type { BoardRow } from '@/types/redesign';
import { OverviewGroup } from './OverviewRow';

function Row({ row }: { row: BoardRow }) {
    const openSubThread = useOpenSubThread();

    return (
        <li className="group relative flex min-h-8 items-center gap-2.5 rounded-[6px] px-1.5 text-[13px] hover:bg-panel-2 max-lg:min-h-11" data-testid={`work-row-${row.threadId ?? row.key}`} data-state={row.state}>
            <StateIcon state={row.state} size={16} />
            {row.threadId === null ? (
                <span className="min-w-0 flex-1 truncate text-body">{row.name}</span>
            ) : (
                <button
                    type="button"
                    onClick={() => openSubThread(row.threadId as string)}
                    title={row.title}
                    className="min-w-0 flex-1 cursor-pointer truncate text-left text-body outline-none after:absolute after:inset-0 after:rounded-[6px] after:content-[''] focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-accent"
                >
                    {row.name}
                    {/* `left-0` keeps this inside the row: after a cut-off name it would make the overview scroll sideways. */}
                    <span className="sr-only left-0">, {stateWord(row)}</span>
                </button>
            )}
            {row.state === 'needs_you' || row.pullRequest === null ? (
                <span className={row.state === 'needs_you' ? 'shrink-0 text-[12px] font-medium text-accent-text' : 'shrink-0 text-[12px] text-muted'} aria-hidden={row.threadId !== null}>{stateWord(row)}</span>
            ) : null}
            {row.pullRequest !== null && <PullRequestNumber pullRequest={row.pullRequest} />}
        </li>
    );
}

/**
 * The sub-threads of a main thread, each with its state and pull request; a click opens one beside this thread. The
 * menu adds one, changes how many run at once and stops them all. A line says so when one waits for a free place.
 */
export function WorkGroup({ thread, board = null, stack = null, reloadStack = () => {}, onAddSubThread }: PanelProps) {
    const [isConfirmingStop, setIsConfirmingStop] = useState(false);
    const [isStopping, setIsStopping] = useState(false);
    const [isEditingLimit, setIsEditingLimit] = useState(false);
    const { save: saveLimit, isSaving } = useAwakeLimit(thread.id, reloadStack);
    const children = stack?.children;
    const reloadRef = useRef(reloadStack);
    reloadRef.current = reloadStack;
    const actions = useMemo(
        () =>
            stackActions(children ?? [], (action, childId) => {
                const route = { takeOver, split, drop }[action];
                router.post(route.url(childId), {}, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0] ?? 'That did not work. Try again.'), onFinish: () => reloadRef.current() });
            }),
        [children],
    );
    useCommandPaletteActions(THREAD_GROUP, actions);

    if (board === null || board.rows.length === 0) {
        return null;
    }

    const rows = inMergeOrder(board.rows);
    const isOpen = thread.status === 'open' && stack !== null;
    const withOwnSandbox = isOpen ? stack.children.filter((child) => child.kind !== 'research') : [];
    const waiting = withOwnSandbox.filter((child) => child.state === 'queued');
    const canChangeLimit = isOpen && stack.canDrive && withOwnSandbox.length > 0;
    const limit = stack?.limit ?? { current: 0, max: 0, oneMore: null, awake: 0, waiting: 0 };
    const menuItems = [
        ...(onAddSubThread === undefined ? [] : [{ key: 'add', label: 'Add a sub-thread', icon: <Plus size={14} />, testId: 'stack-add', onSelect: onAddSubThread }]),
        ...(canChangeLimit ? [{ key: 'limit', label: 'How many run at once', icon: <Gauge size={14} />, testId: 'stack-limit-change', onSelect: () => setIsEditingLimit(true) }] : []),
        ...(isOpen && stack.canStop && stack.children.length > 0 ? [{ key: 'stop', label: 'Stop all sub-threads', icon: <OctagonX size={14} />, danger: true, dividerAbove: true, testId: 'stack-stop', onSelect: () => setIsConfirmingStop(true) }] : []),
    ];

    const stopAll = () => {
        router.post(stop.url(thread.id), {}, {
            preserveScroll: true,
            onStart: () => setIsStopping(true),
            onFinish: () => {
                setIsStopping(false);
                setIsConfirmingStop(false);
                reloadStack();
            },
        });
    };

    return (
        <OverviewGroup
            title="Work"
            aside={
                <>
                    {rows.length > 1 && rows.some((row) => row.position !== null) && <span className="ml-auto text-[12px] font-normal text-muted">in merge order</span>}
                    {menuItems.length > 0 && (
                        <Menu
                            trigger={<MoreHorizontal size={14} aria-hidden />}
                            aria-label="Sub-threads menu"
                            className="-mr-1.5 size-7 justify-center p-0 text-muted first:ml-auto hover:text-body max-lg:size-10"
                            align="end"
                            items={menuItems}
                            data-testid="stack-menu"
                        />
                    )}
                </>
            }
            testId="overview-work"
        >
            <ul className="-mx-1.5 m-0 flex list-none flex-col p-0">
                {rows.map((row) => (
                    <Row key={row.key} row={row} />
                ))}
            </ul>
            {waiting.length > 0 && !isEditingLimit && (
                <p className="mt-2 mb-0 text-[12.5px] text-muted" data-testid="stack-waiting">
                    {waiting.length === 1 ? `${readableName(waiting[0].name)} waits` : `${waiting.length} sub-threads wait`} for a free place.{limit.current > 0 && ` ${limit.current === 1 ? 'One runs' : `${limit.current} run`} at a time.`}
                    {canChangeLimit && limit.oneMore !== null && (
                        <>
                            {' '}
                            <Button variant="link" onClick={() => saveLimit(limit.oneMore ?? 0)} disabled={isSaving} data-testid="stack-raise-limit">
                                Allow {limit.oneMore} at a time
                            </Button>
                        </>
                    )}
                </p>
            )}
            <Fold isOpen={isEditingLimit}>
                <div className="mt-2.5">
                    <AwakeLimitEditor current={limit.current} max={limit.max} isSaving={isSaving} onSave={(value) => saveLimit(value, () => setIsEditingLimit(false))} onCancel={() => setIsEditingLimit(false)} />
                </div>
            </Fold>
            <ConfirmDialog
                open={isConfirmingStop}
                onOpenChange={setIsConfirmingStop}
                title="Stop all sub-threads?"
                body="Every running turn in this thread and its sub-threads stops, and waiting sub-threads are dropped. Nothing is deleted."
                confirmLabel="Stop all sub-threads"
                onConfirm={stopAll}
                busy={isStopping}
                confirmTestId="stack-stop-confirm"
            />
        </OverviewGroup>
    );
}
