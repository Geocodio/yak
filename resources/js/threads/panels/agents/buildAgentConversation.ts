import type { ThreadAgentMessage } from '@/types/thread-agents';
import type { AgentEntry, ThreadEventState, TranscriptEntry } from '@/types/thread-events';
import type { ThreadMessage } from '@/types/threads';
import { foldConversation } from '../../../components/threads/conversation/foldConversation.ts';
import { mergeConversation, type ConversationEntry } from '../../../components/threads/conversation/mergeConversation.ts';
import { projectConversation } from '../../../components/threads/conversation/projectConversation.ts';
import { renderMarkdown } from '../../streaming/streamingMarkdown.ts';
import type { AgentRowData } from './agentsState';

/** What every agent of the thread wrote, whether the thread's history has loaded, and a way to ask for it again. */
export type AgentFeed = { entries: ThreadEventState['agentEntries']; connection: ThreadEventState['connection']; retry: () => void };

export const NO_AGENT_FEED: AgentFeed = { entries: {}, connection: 'connecting', retry: () => {} };

/** What one agent wrote, in order. Its lines carry its task id, or the id of the tool call that started it. */
export function entriesOfAgent(feed: AgentFeed, agent: Pick<AgentRowData, 'id' | 'toolUseId'>): AgentEntry[] {
    const byCall = agent.toolUseId === null ? undefined : feed.entries[agent.toolUseId];
    const own = feed.entries[agent.id] ?? [];

    return byCall === undefined ? own : [...own, ...byCall].sort((a, b) => a.sequence - b.sequence);
}

/** The history arrives in pages, so an agent's steps show once all of it has landed; a lost connection keeps what is there. */
export function agentFeedStatus(feed: AgentFeed, entries: AgentEntry[]): 'loading' | 'ready' | 'error' {
    if (feed.connection === 'live') {
        return 'ready';
    }

    return feed.connection === 'offline' ? (entries.length > 0 ? 'ready' : 'error') : 'loading';
}

/** The message id of a follow-up starts with this, so the view knows it is Yak that speaks. */
export const FOLLOW_UP_PREFIX = 'agent-follow-up-';

/** The first letters of the first and the last word, the same rule as `User::initialsOf()` on the server. */
function initialsOf(name: string): string {
    const words = name.trim().split(/\s+/);

    return [words[0], ...words.slice(1).slice(-1)].map((word) => word.charAt(0).toUpperCase()).join('');
}

function asThreadMessage(id: string, message: Pick<ThreadAgentMessage, 'text' | 'authorName' | 'sentAt'>): ThreadMessage {
    return {
        id,
        uuid: id,
        text: message.text,
        authorName: message.authorName ?? 'You',
        authorInitials: initialsOf(message.authorName ?? 'You'),
        via: null,
        isReply: false,
        isRetry: false,
        retryNumber: null,
        model: null,
        effort: null,
        state: 'pending',
        canEditText: false,
        intent: null,
        sendKey: null,
        mode: null,
        sentAt: message.sentAt,
        readAfterSequence: null,
        attachmentIds: [],
        bodyHtml: renderMarkdown(message.text),
        attachments: [],
    };
}

/**
 * One agent's conversation, built and folded by the rules of the thread: its steps are one line with the live step, and
 * its words and the messages of people stand around it. A message sits where Yak passed it on; one that still waits is last.
 * What Yak asked when it resumed the agent stands where the agent went on.
 */
export function buildAgentConversation(entries: AgentEntry[], messages: ThreadAgentMessage[], { isWorking, openKeys }: { isWorking: boolean; openKeys: ReadonlySet<string> }): ConversationEntry[] {
    const passedOn = messages.flatMap((message): AgentEntry[] => {
        if (message.forwardedAt === null) {
            return [];
        }

        const passedAt = Date.parse(message.forwardedAt);
        const before = entries.filter((entry) => Date.parse(entry.at) <= passedAt).at(-1);

        return [{ sequence: before?.sequence ?? 0, at: message.forwardedAt, entry: { role: 'user', uuid: `agent-message-${message.id}`, text: message.text, kind: 'steer' } }];
    });
    // Each block of an agent's message arrives as an entry of its own under the same message id, so the sequence keeps their keys apart.
    const source = [...entries.map((each) => (each.entry.role === 'assistant' ? { ...each, entry: { ...each.entry, messageId: `${each.entry.messageId}:${each.sequence}` } satisfies TranscriptEntry } : each)), ...passedOn].sort((a, b) => a.sequence - b.sequence);
    const followUps = entries.flatMap((each) => (each.entry.role === 'user' && each.entry.kind === 'steer' ? [{ id: `${FOLLOW_UP_PREFIX}${each.sequence}`, sequence: each.sequence, text: each.entry.text, authorName: 'Yak', sentAt: each.at }] : []));
    const { items: projected, readSequences } = projectConversation(
        { entries: source.map((each) => each.entry), streamingBlocks: {}, lastSequence: source.at(-1)?.sequence ?? 0 },
        source.map((each) => each.sequence),
        source.map((each) => each.at),
    );

    // A step without a result ended with its agent, such as when the runner stopped in the middle of it.
    const items = isWorking ? projected : projected.map((item) => (item.steps === undefined ? item : { ...item, running: false, steps: item.steps.map((step) => ({ ...step, running: false })) }));

    return foldConversation(mergeConversation([...messages.map((message) => asThreadMessage(`agent-message-${message.id}`, message)), ...followUps.map((followUp) => asThreadMessage(followUp.id, followUp))], [...Object.keys(readSequences), ...followUps.map((followUp) => followUp.id)], items, { ...readSequences, ...Object.fromEntries(followUps.map((followUp) => [followUp.id, followUp.sequence])) }), {
        lastReadSequence: null,
        openKeys,
        watched: [{ after: 0, until: Infinity }],
        isWorking,
        // The card of an agent this one started has its own state and Stop button, so it never folds away.
        keepShown: new Set(items.filter((item) => item.kind === 'agent').map((item) => item.key)),
    });
}
