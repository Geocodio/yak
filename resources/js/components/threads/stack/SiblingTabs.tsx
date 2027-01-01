import { cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { useLayoutEffect, useRef } from 'react';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { readableName } from '@/components/threads/conversation/stackLine';
import { ChildStateDot, CHILD_STATE_LABEL } from '@/components/threads/stack/ChildStateDot';
import { show } from '@/routes/threads';
import { childDisplayState } from '@/threads/panels/agents/agentsState';
import { panelFrameUrl } from '@/threads/dock/panelFrame';
import type { StackChild, StackData } from '@/types/stack';

/** The state of a sub-thread as the board shows it, with its words for a screen reader; the live dot until the board is known. */
export function ChildMark({ child, stack }: { child: StackChild; stack: StackData }) {
    const known = stack.boardStates?.[child.id];
    const state = childDisplayState(child.state, child.kind);

    return (
        <>
            {known === undefined ? <ChildStateDot state={state} /> : <StateIcon state={known.state} size={14} />}
            <span className="sr-only">{known?.text ?? CHILD_STATE_LABEL[state]}:</span>
        </>
    );
}

/** The sub-threads of one parent as tabs, so a person moves between siblings in one click. Hidden when there is nobody to switch to. */
export function SiblingTabs({ stack, currentId, isInFrame = false, className }: { stack: StackData | null; currentId: string; isInFrame?: boolean; className?: string }) {
    const tabs = useRef<HTMLElement>(null);
    const hasTabs = stack !== null && !stack.isRoot && stack.children.length >= 2;

    // The current tab stands in the middle of a row that is too long. Only the row scrolls, never the page around it.
    useLayoutEffect(() => {
        const row = tabs.current;
        const current = row?.querySelector('[aria-current]')?.getBoundingClientRect();

        if (row !== null && current !== undefined) {
            const { left, width } = row.getBoundingClientRect();
            row.scrollLeft += current.left + current.width / 2 - left - width / 2;
        }
    }, [currentId, hasTabs]);

    if (stack === null || stack.isRoot || stack.children.length < 2) {
        return null;
    }

    return (
        <nav ref={tabs} aria-label="Sub-threads of the same main thread" className={cn('flex min-w-0 shrink-0 gap-1 overflow-x-auto px-3 py-1.5 [scrollbar-width:thin]', className)} data-testid="sibling-tabs">
            {stack.children.map((child) => {
                const isCurrent = child.id === currentId;

                return (
                    <Link
                        key={child.id}
                        href={isInFrame ? panelFrameUrl(show.url(child.id)) : show.url(child.id)}
                        data-stays-in-frame={isInFrame ? '' : undefined}
                        aria-current={isCurrent ? 'page' : undefined}
                        data-testid={`sibling-tab-${child.id}`}
                        className={cn(
                            'inline-flex h-7 min-w-[5.5rem] max-w-[12rem] shrink items-center gap-1.5 rounded-pill px-2.5 text-[12.5px] no-underline transition-colors duration-150 motion-reduce:transition-none',
                            isCurrent ? 'bg-panel-2 font-medium text-body shadow-[0_0_0_1px_var(--hair)]' : 'text-muted hover:bg-panel-2 hover:text-body',
                        )}
                    >
                        <ChildMark child={child} stack={stack} />
                        <span className="truncate">{readableName(child.name)}</span>
                    </Link>
                );
            })}
        </nav>
    );
}
