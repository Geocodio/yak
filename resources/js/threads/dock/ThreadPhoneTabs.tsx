import { cn } from '@geocodio/console-ui';
import { useAgents } from '@/threads/panels/agents/AgentsContext';
import { agentsTabCount } from '@/threads/panels/agents/agentsState';
import { useThreadReviews } from '@/threads/panels/review/reviewFocus';
import { needsCount, viewsOf } from '@/threads/panels/review/reviewTab';
import { phoneTabs, type PhoneTabId } from './dockState';

type Props = { registeredDockIds: string[]; active: PhoneTabId; isWorking: boolean; changesCount: number; hasNewPage?: boolean; onSelect: (id: PhoneTabId) => void };

/** Chat, Overview and the registered views as one tab row under `lg`; desktop shows the views side by side instead. */
export function ThreadPhoneTabs({ registeredDockIds, active, isWorking, changesCount, hasNewPage = false, onSelect }: Props) {
    const agents = useAgents();
    const agentsCount = agents === null ? 0 : agentsTabCount(agents.rows);
    const decisions = needsCount(viewsOf(useThreadReviews()));

    return (
        <div role="tablist" aria-label="Thread views" className="flex shrink-0 overflow-x-auto border-b border-hair [scrollbar-width:none] lg:hidden" data-testid="thread-phone-tabs">
            {phoneTabs(registeredDockIds).map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={tab.id === active}
                    data-testid={`thread-phone-tab-${tab.id}`}
                    onClick={() => onSelect(tab.id)}
                    className={cn('-mb-px flex h-11 min-w-fit flex-1 cursor-pointer items-center justify-center gap-1 px-0.5 whitespace-nowrap border-b-2 text-[13px]', tab.id === active ? 'border-accent font-medium text-body' : 'border-transparent text-muted')}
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
    );
}
