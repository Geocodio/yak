import { Button } from '@geocodio/console-ui';
import { ArrowDown, Bot } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AgentItemCard, PhaseTiles } from '@/components/threads/conversation/AgentCard';
import { ClaudeMessage, type MessageAuthor } from '@/components/threads/conversation/ClaudeMessage';
import { ConversationSkeleton } from '@/components/threads/conversation/Conversation';
import type { ConversationItem } from '@/components/threads/conversation/conversationItem';
import { EditsBlock } from '@/components/threads/conversation/EditsBlock';
import { latestEntryKey } from '@/components/threads/conversation/latestEntryKey';
import { PersonMessage } from '@/components/threads/conversation/PersonMessage';
import { RunLogButton } from '@/components/threads/conversation/RunLogButton';
import { StepsLine } from '@/components/threads/conversation/StepsLine';
import { useStickToBottom } from '@/components/threads/conversation/useStickToBottom';
import { WaitingRow } from '@/components/threads/conversation/WaitingRow';
import { renderMarkdown } from '@/threads/streaming/streamingMarkdown';
import type { ThreadAgentMessage } from '@/types/thread-agents';
import type { AgentEntry } from '@/types/thread-events';
import { buildAgentConversation, FOLLOW_UP_PREFIX } from './buildAgentConversation';
import type { AgentsContextValue } from './AgentsContext';
import { agentTitle, isRunning, type AgentRowData } from './agentsState';

const TASK_KEY = 'task';

const botAvatar = (
    <span className="mt-0.5 grid size-6 shrink-0 place-items-center rounded-pill bg-panel-2 text-muted" aria-hidden>
        <Bot size={14} />
    </span>
);

const written = (key: string, text: string, at: string | null, rest: Partial<ConversationItem> = {}): ConversationItem => ({ kind: 'text', key, sequence: 0, role: 'assistant', text, html: renderMarkdown(text), ...(at === null ? {} : { at }), ...rest });

/** What an agent that ended leaves to say: its report when none is among its words, or why there is none. */
function Ending({ agent, author, hasReport, hasSteps }: { agent: AgentRowData; author: MessageAuthor; hasReport: boolean; hasSteps: boolean }) {
    const name = agent.kind === 'workflow' ? 'workflow' : 'subagent';

    if (agent.status === 'failed') {
        return (
            <p className="ml-9 rounded-[10px] bg-fail-soft px-3 py-2.5 text-[13px] text-fail" data-testid="agent-ended">
                {agent.summary || `This ${name} failed.`} What it changed is still in this thread.
            </p>
        );
    }

    if (agent.status === 'stopped') {
        return (
            <p className="ml-9 text-[13px] text-muted" data-testid="agent-ended">
                This {name} was stopped. What it changed is still in this thread.
            </p>
        );
    }

    if (!hasReport && agent.summary) {
        return <ClaudeMessage author={author} item={written(`report-${agent.id}`, agent.summary, agent.finishedAt)} />;
    }

    return hasSteps ? null : (
        <p className="ml-9 text-[13px] text-muted" data-testid="agent-ended">
            This {name} left no steps.
        </p>
    );
}

/**
 * One agent's work as a conversation, drawn with the rows of the thread: the task it got, its steps as they happen, its
 * words, and what people told it. A running agent opens at its newest step, a finished one at its task.
 */
export function AgentConversation({ agents, agent, parent, entries, status, messages, sentCount, onOpenChanges }: { agents: AgentsContextValue; agent: AgentRowData; parent: AgentRowData | null; entries: AgentEntry[]; status: 'loading' | 'ready' | 'error'; messages: ThreadAgentMessage[]; /** How many messages this person sent from here. */ sentCount: number; onOpenChanges?: (path?: string) => void }) {
    const [openKeys, setOpenKeys] = useState<ReadonlySet<string>>(new Set());
    const isWorking = isRunning(agent);
    const rows = useMemo(() => (status === 'ready' ? buildAgentConversation(entries, messages, { isWorking, openKeys }) : []), [entries, messages, isWorking, openKeys, status]);
    const { scroller, content, hasNew, jumpToNewest } = useStickToBottom(agent.id, isWorking, latestEntryKey(rows));
    const seenSentCount = useRef(sentCount);
    // The person's own message always comes into view, also after they scrolled up.
    useEffect(() => {
        if (sentCount > seenSentCount.current) {
            jumpToNewest();
        }
        seenSentCount.current = sentCount;
    }, [sentCount, jumpToNewest]);
    const toggle = (key: string) => setOpenKeys((keys) => (keys.has(key) ? new Set([...keys].filter((each) => each !== key)) : new Set([...keys, key])));

    const author: MessageAuthor = { name: agent.kind === 'workflow' ? 'Workflow' : 'Subagent', avatar: botAvatar };
    const firstAt = entries[0]?.at;
    // A resumed agent started again after its first steps; its task is as old as those.
    const taskAt = firstAt !== undefined && (agent.startedAt === null || Date.parse(firstAt) < Date.parse(agent.startedAt)) ? firstAt : agent.startedAt;
    const task = useMemo(() => (agent.prompt ? written(`${TASK_KEY}-${agent.id}`, agent.prompt, taskAt, { fold: 'conclusion' }) : null), [agent.id, agent.prompt, taskAt]);
    /** Who gave the agent its task: Yak, or the agent that started it. */
    const giver: MessageAuthor = parent === null ? { name: 'Yak' } : { name: agentTitle(parent), avatar: botAvatar };
    const last = rows.at(-1);
    /** The last row the agent itself wrote; a message of a person can come after it. */
    const lastOwn = rows.filter((row) => row.type === 'event').at(-1);
    const hasLiveRow = rows.some((row) => row.type === 'event' && (row.item.isLive === true || (row === last && row.item.kind === 'agent')));

    return (
        <div ref={scroller} tabIndex={0} role="region" aria-label={`Steps of ${agentTitle(agent)}`} className="min-h-0 flex-1 overflow-x-hidden overflow-y-auto px-5 py-5" data-testid="agent-conversation" data-status={status}>
            <div ref={content} className="@container mx-auto flex max-w-[760px] flex-col gap-4">
                {task !== null && (
                    <div data-testid="agent-detail-task">
                        <ClaudeMessage author={{ ...giver, note: `gave this ${agent.kind === 'workflow' ? 'workflow' : 'subagent'} its task` }} item={{ ...task, isOpen: openKeys.has(TASK_KEY) }} onToggle={() => toggle(TASK_KEY)} />
                    </div>
                )}
                {agent.kind === 'workflow' && <PhaseTiles agent={agent} />}
                {status === 'loading' && <ConversationSkeleton />}
                {status === 'error' && (
                    <div className="ml-9 flex items-center gap-2 text-[13px] text-fail" role="alert" data-testid="agent-log-error">
                        <span className="flex-1">The steps of this subagent did not load.{isWorking && ' The subagent itself keeps working.'}</span>
                        <Button variant="secondary" className="h-8 shrink-0" onClick={agents.feed.retry} data-testid="agent-log-retry">
                            Try again
                        </Button>
                    </div>
                )}
                {rows.map((row) => {
                    if (row.type === 'person' && row.message.id.startsWith(FOLLOW_UP_PREFIX)) {
                        return (
                            <div key={row.message.id} data-testid="agent-follow-up">
                                <ClaudeMessage author={giver} item={{ kind: 'text', key: row.message.id, sequence: 0, role: 'assistant', at: row.message.sentAt, html: row.message.bodyHtml }} />
                            </div>
                        );
                    }

                    if (row.type === 'person') {
                        return (
                            <div key={row.message.id} data-testid="agent-message">
                                <PersonMessage message={row.message} pending={row.pending} deliveryNote={!row.pending ? 'Yak passed it on' : isWorking ? 'Waiting for Yak to pass it on' : 'The subagent ended before Yak passed it on'} onOpenMedia={() => {}} />
                            </div>
                        );
                    }

                    const { item } = row;

                    if (item.kind === 'steps') {
                        return (
                            <StepsLine key={item.key} item={item} onToggle={() => toggle(item.key)} renderMember={(member) => (member.kind === 'edits' ? <EditsBlock item={member} onOpenChanges={onOpenChanges} /> : null)}>
                                <div>
                                    <RunLogButton testId="agent-full-log" onOpen={() => agents.openFullLog(agent)} />
                                </div>
                            </StepsLine>
                        );
                    }

                    return item.kind === 'agent' && item.toolUseId !== undefined ? <AgentItemCard key={item.key} toolUseId={item.toolUseId} fallbackTitle={item.text ?? 'Subagent'} /> : <ClaudeMessage key={item.key} author={author} item={item} />;
                })}
                {status === 'ready' && isWorking && !hasLiveRow && (
                    <div className="ml-9" data-testid="agent-thinking">
                        <WaitingRow kind="thinking" since={last?.type === 'event' ? (last.item.at ?? null) : agent.startedAt} />
                    </div>
                )}
                {status === 'ready' && !isWorking && <Ending agent={agent} author={author} hasReport={lastOwn?.item.kind === 'text'} hasSteps={lastOwn !== undefined} />}
            </div>
            {hasNew && (
                <button type="button" onClick={jumpToNewest} className="sticky bottom-1 z-[2] mx-auto mt-3 flex w-fit cursor-pointer items-center gap-1.5 rounded-pill border border-hair bg-panel px-3 py-1.5 text-[12px] font-medium text-body shadow-card" data-testid="agent-jump-to-newest">
                    <ArrowDown size={13} aria-hidden />
                    New steps
                </button>
            )}
        </div>
    );
}
