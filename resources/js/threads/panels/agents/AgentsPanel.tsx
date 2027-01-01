import { cn } from '@geocodio/console-ui';
import { Bot, Workflow } from 'lucide-react';
import { useMemo, useState } from 'react';
import type { PanelProps } from '@/threads/panels';
import type { ThreadAgentMessage, ThreadAgentsData } from '@/types/thread-agents';
import { AgentDetail } from './AgentDetail';
import { AgentStatusDot } from './AgentStatusDot';
import { useAgents, useAgentsNow } from './AgentsContext';
import { agentTitle, buildTree, flattenTree, rowSubtitle, runningSummary, type AgentListRow } from './agentsState';
import { StopAllControl } from './StopControls';
import { SubagentOrSubThread, SubagentOrSubThreadLink } from './SubagentOrSubThread';

const INDENT_PX = 22;

/** One array for an agent nobody wrote to, so its conversation is not built again on every tick of the clock. */
const NO_MESSAGES: ThreadAgentMessage[] = [];

const rowClass = 'flex w-full min-w-0 items-start gap-2.5 rounded-card py-2 pr-2 text-left focus-visible:outline-2 focus-visible:outline-accent';

function MainRow({ main }: { main: ThreadAgentsData['main'] }) {
    const state = { working: 'Working', waiting: `Waiting for ${main.runningAgents === 1 ? '1 subagent' : `${main.runningAgents} subagents`}`, idle: 'Idle' }[main.state];
    const steps = main.state === 'working' && main.stepsThisTurn !== null ? ` · ${main.stepsThisTurn} ${main.stepsThisTurn === 1 ? 'step' : 'steps'} this turn` : '';

    return (
        <li className={cn(rowClass, 'pl-2')} data-testid="agents-main-row">
            <span className={cn('mt-[7px] inline-block size-2 shrink-0 rounded-pill', main.state === 'working' ? 'animate-pulse bg-info motion-reduce:animate-none' : main.state === 'waiting' ? 'bg-warn' : 'bg-idle')} aria-hidden />
            <img src="/mascot-avatar.png" alt="" className="mt-0.5 size-[18px] shrink-0 rounded-pill" />
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="text-[14px] font-medium text-body">Yak (this thread)</span>
                <span className="text-[12px] text-muted">{`${state}${steps}`}</span>
            </span>
        </li>
    );
}

function AgentTreeRow({ row, isSelected, now, onSelect }: { row: AgentListRow; isSelected: boolean; now: number; onSelect: () => void }) {
    const Icon = row.agent.kind === 'workflow' ? Workflow : Bot;

    return (
        <li>
            <button
                type="button"
                aria-pressed={isSelected}
                onClick={onSelect}
                className={cn(rowClass, 'cursor-pointer hover:bg-panel-2', isSelected && 'bg-panel-2')}
                style={{ paddingLeft: 8 + INDENT_PX * (row.depth + 1) }}
                data-testid="agent-row"
                data-agent-id={row.agent.id}
                data-status={row.agent.status}
            >
                <AgentStatusDot status={row.agent.status} className="mt-[7px]" />
                <Icon size={16} aria-hidden className="mt-0.5 shrink-0 text-muted" />
                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <span className={cn('break-words font-medium text-body', row.depth === 0 ? 'text-[14px]' : 'text-[13px]')}>{agentTitle(row.agent)}</span>
                    <span className="truncate text-[12px] text-muted">{rowSubtitle(row.agent, now)}</span>
                </span>
            </button>
        </li>
    );
}

/** Yak and its subagents on this thread, as a tree, with the conversation of the selected one beside it. The sub-threads stand on the board. */
export function AgentsPanel({ modelLabels = {}, onOpenChanges }: PanelProps) {
    const agents = useAgents();
    const now = useAgentsNow();
    const [sentMessages, setSentMessages] = useState<Record<string, ThreadAgentMessage[]>>({});
    const rows = useMemo(() => flattenTree(buildTree(agents?.rows ?? [])), [agents?.rows]);

    if (agents === null) {
        return null;
    }

    const selected = rows.find((row) => row.agent.id === agents.selectedId) ?? null;
    const summary = runningSummary(agents.running);
    const runningCount = agents.running.agents + agents.running.workflows;
    const isEmpty = agents.rows.length === 0;

    return (
        <div className="@container flex min-h-0 flex-1 flex-col" data-testid="agents-panel">
            <div className="flex min-h-0 flex-1 flex-col @2xl:flex-row">
                <div className={cn('min-h-0 flex-col overflow-y-auto border-hair pb-4 @2xl:flex @2xl:w-[290px] @2xl:flex-none @2xl:border-r', isEmpty ? 'flex flex-none' : selected === null ? 'flex flex-1' : 'hidden')} data-testid="agents-list">
                    <div className="flex items-start justify-between gap-2.5 px-3.5 pt-3.5 pb-1.5">
                        <div className="flex min-w-0 flex-col gap-0.5">
                            <h2 className="text-[13px] font-semibold text-body">Subagents</h2>
                            <SubagentOrSubThreadLink />
                        </div>
                        {agents.canDrive && runningCount > 0 && <StopAllControl threadId={agents.threadId} runningCount={runningCount} />}
                    </div>
                    <p className="sr-only" role="status" data-testid="agents-running-summary">
                        {summary ?? 'Nothing is running.'}
                    </p>
                    <ul className="flex flex-col gap-0.5 px-2">
                        <MainRow main={agents.main} />
                        {rows.map((row) => (
                            <AgentTreeRow key={row.agent.id} row={row} isSelected={row.agent.id === agents.selectedId} now={now} onSelect={() => agents.select(row.agent.id)} />
                        ))}
                    </ul>
                </div>
                <div className={cn('min-h-0 min-w-0 flex-1 flex-col', selected === null && !isEmpty ? 'hidden @2xl:flex' : 'flex')} data-testid="agents-detail-pane">
                    {isEmpty ? (
                        <div className="flex w-full max-w-[600px] flex-col gap-3 overflow-y-auto p-6 @2xl:m-auto" data-testid="agents-empty">
                            <div>
                                <h2 className="text-[15px] font-semibold text-body">No subagents yet</h2>
                                <p className="mt-1 text-[13px] text-muted">When Yak hands part of the work to a subagent, you can follow it here, step by step.</p>
                            </div>
                            <SubagentOrSubThread />
                        </div>
                    ) : selected === null ? (
                        <p className="m-auto px-6 text-center text-[13px] text-muted" data-testid="agents-detail-empty">
                            Pick a subagent to see what it is doing.
                        </p>
                    ) : (
                        <AgentDetail
                            key={selected.agent.id}
                            agent={selected.agent}
                            parent={selected.parent}
                            modelLabels={modelLabels}
                            localMessages={sentMessages[selected.agent.id] ?? NO_MESSAGES}
                            onSent={(message) => setSentMessages((previous) => ({ ...previous, [selected.agent.id]: [...(previous[selected.agent.id] ?? []), message] }))}
                            onBack={() => agents.select(null)}
                            onOpenChanges={onOpenChanges}
                        />
                    )}
                </div>
            </div>
        </div>
    );
}
