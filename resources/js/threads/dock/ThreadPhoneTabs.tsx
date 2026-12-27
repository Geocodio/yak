import { cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { useAgents } from '@/threads/panels/agents/AgentsContext';
import { agentsTabCount } from '@/threads/panels/agents/agentsState';
import { useThreadReviews } from '@/threads/panels/review/reviewFocus';
import { needsCount, viewsOf } from '@/threads/panels/review/reviewTab';
import { phoneTabs, type PhoneTabId } from './dockState';

type Props = { registeredDockIds: string[]; active: PhoneTabId; isWorking: boolean; changesCount: number; hasNewPage?: boolean; isIdea?: boolean; onSelect: (id: PhoneTabId) => void };

/** Chat, Overview and the registered views as one tab row under `lg`; desktop shows the views side by side instead. */
export function ThreadPhoneTabs({ registeredDockIds, active, isWorking, changesCount, hasNewPage = false, isIdea = false, onSelect }: Props) {
    const agents = useAgents();
    const agentsCount = agents === null ? 0 : agentsTabCount(agents.rows);
    const decisions = needsCount(viewsOf(useThreadReviews()));

    const rowRef = useRef<HTMLDivElement>(null);
    const [hidden, setHidden] = useState({ left: false, right: false });
    const measure = () => {
        const { scrollLeft = 0, scrollWidth = 0, clientWidth = 0 } = rowRef.current ?? {};
        const next = { left: scrollLeft > 4, right: scrollLeft + clientWidth < scrollWidth - 4 };
        setHidden((current) => (current.left === next.left && current.right === next.right ? current : next));
    };

    useEffect(() => {
        const observer = new ResizeObserver(measure);
        observer.observe(rowRef.current!);

        return () => observer.disconnect();
    }, []);

    // A view can open from a card in the chat, so its tab may be off the screen.
    useEffect(() => {
        const row = rowRef.current!;
        const tab = row.querySelector<HTMLElement>('[aria-selected="true"]');
        if (tab !== null) {
            row.scrollTo({ left: tab.offsetLeft - (row.clientWidth - tab.offsetWidth) / 2, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }
    }, [active]);

    return (
        <div className="relative shrink-0 border-b border-hair lg:hidden">
            {/* The fades say that the row goes on. */}
            {(['left', 'right'] as const).map((side) => (
                <span key={side} aria-hidden className={cn('pointer-events-none absolute inset-y-0 z-10 w-8 from-app to-transparent transition-opacity duration-150 motion-reduce:transition-none', side === 'left' ? 'left-0 bg-linear-to-r' : 'right-0 bg-linear-to-l', !hidden[side] && 'opacity-0')} />
            ))}
            <div ref={rowRef} onScroll={measure} role="tablist" aria-label="Thread views" className="relative flex overflow-x-auto overscroll-x-contain px-1.5 [scrollbar-width:none]" data-testid="thread-phone-tabs">
                {phoneTabs(registeredDockIds, isIdea).map((tab) => (
                    <button
                        key={tab.id}
                        type="button"
                        role="tab"
                        aria-selected={tab.id === active}
                        data-testid={`thread-phone-tab-${tab.id}`}
                        onClick={() => onSelect(tab.id)}
                        className={cn('-mb-px flex h-11 min-w-fit flex-1 cursor-pointer items-center justify-center gap-1.5 px-3 whitespace-nowrap border-b-2 text-[14px] [-webkit-tap-highlight-color:transparent]', tab.id === active ? 'border-accent font-medium text-body' : 'border-transparent text-muted')}
                    >
                        {tab.label}
                        {tab.id === 'chat' && isWorking && <span className="size-1.5 animate-pulse rounded-pill bg-info motion-reduce:animate-none" data-testid="thread-phone-tab-chat-dot" aria-label="Yak is working" />}
                        {tab.id === 'preview' && hasNewPage && <span className="size-1.5 rounded-pill bg-accent" role="img" aria-label="New page" data-testid="thread-phone-tab-preview-dot" />}
                        {tab.id === 'agents' && agentsCount > 0 && <span className="inline-grid h-4 min-w-4 place-items-center rounded-pill bg-panel-2 px-1 text-[10.5px] font-medium tabular-nums text-muted" data-testid="thread-phone-tab-agents-count">{agentsCount}</span>}
                        {tab.id === 'review' && decisions > 0 && <span className="inline-grid h-4 min-w-4 place-items-center rounded-pill bg-accent-soft px-1 text-[10.5px] font-medium tabular-nums text-accent-text" data-testid="thread-phone-tab-review-count">{decisions}</span>}
                        {tab.id === 'files' && changesCount > 0 && <span className="inline-grid h-4 min-w-4 place-items-center rounded-pill bg-panel-2 px-1 text-[10.5px] font-medium tabular-nums text-muted">{changesCount}</span>}
                    </button>
                ))}
            </div>
        </div>
    );
}
