import { Button } from '@geocodio/console-ui';
import { ArrowLeft } from 'lucide-react';
import type { ThreadAgentMessage } from '@/types/thread-agents';
import { useMemo } from 'react';
import { AgentConversation } from './AgentConversation';
import { agentFeedStatus, entriesOfAgent, NO_AGENT_FEED } from './buildAgentConversation';
import { AgentMessageBox, sentMessages } from './AgentMessages';
import { useAgents } from './AgentsContext';
import { agentTitle, detailLine, isRunning, type AgentRowData } from './agentsState';
import { AgentStatusDot } from './AgentStatusDot';
import { StopAgentButton } from './StopControls';

/** The selected agent: how it is going, its work as a conversation, and a box to message it. */
export function AgentDetail({ agent, parent, modelLabels, localMessages, onSent, onBack, onOpenChanges }: { agent: AgentRowData; parent: AgentRowData | null; modelLabels: Record<string, string>; localMessages: ThreadAgentMessage[]; onSent: (message: ThreadAgentMessage) => void; onBack: () => void; onOpenChanges?: (path?: string) => void }) {
    const agents = useAgents();
    // The context changes every second with its clock; the feed only when an agent writes.
    const feed = agents?.feed ?? NO_AGENT_FEED;
    const entries = useMemo(() => entriesOfAgent(feed, agent), [feed, agent]);
    const messages = useMemo(() => sentMessages(agent, localMessages), [agent, localMessages]);

    if (agents === null) {
        return null;
    }

    const status = agentFeedStatus(feed, entries);

    return (
        <div className="flex min-h-0 min-w-0 flex-1 flex-col" data-testid="agent-detail" data-agent-id={agent.id}>
            <div className="flex items-start gap-3 border-b border-hair px-5 py-3.5">
                <Button variant="tertiary" className="h-8 shrink-0 @2xl:hidden" icon={<ArrowLeft size={14} />} onClick={onBack} aria-label="Back to all subagents" data-testid="agent-detail-back" />
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <h2 className="text-[15px] font-semibold wrap-break-word text-body" data-testid="agent-detail-title">
                        {agentTitle(agent)}
                    </h2>
                    <p className="flex items-start gap-1.5 text-[12px] text-muted">
                        <AgentStatusDot status={agent.status} className="mt-[5px]" />
                        <span className="tnum">{detailLine(agent, agents.now, modelLabels)}</span>
                    </p>
                </div>
                {agents.canDrive && <StopAgentButton threadId={agents.threadId} agent={agent} label={agent.kind === 'workflow' ? 'Stop workflow' : 'Stop subagent'} />}
            </div>
            {agent.stopError !== null && isRunning(agent) && (
                <p role="alert" className="border-b border-hair bg-fail-soft px-5 py-2 text-[12.5px] text-fail" data-testid="agent-stop-error">
                    Yak could not stop this subagent: {agent.stopError}
                </p>
            )}
            {/* The view opens again once the steps have loaded, so it starts at the right place and never calls them new. */}
            <AgentConversation key={status} agents={agents} agent={agent} parent={parent} entries={entries} status={status} messages={messages} sentCount={localMessages.length} onOpenChanges={onOpenChanges} />
            {agents.canDrive && <AgentMessageBox threadId={agents.threadId} agent={agent} onSent={onSent} />}
        </div>
    );
}
