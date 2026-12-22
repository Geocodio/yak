import { Button } from '@geocodio/console-ui';
import { useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { store } from '@/routes/threads/agents/messages';
import type { ThreadAgentMessage } from '@/types/thread-agents';
import type { AgentRowData } from './agentsState';

const MAX_LENGTH = 5000;

/** What the agent was told: the page's messages, then any sent since the page was read that it does not list yet. */
export function sentMessages(agent: AgentRowData, local: ThreadAgentMessage[]): ThreadAgentMessage[] {
    const known = new Set(agent.messages.map((message) => message.id));

    return [...agent.messages, ...local.filter((message) => !known.has(message.id))];
}

const ENDED = {
    completed: 'has finished. Write to Yak in the thread to go on with its work.',
    failed: 'has stopped working. Write to Yak in the thread to try again.',
    stopped: 'was stopped. Write to Yak in the thread to go on with its work.',
} as const;

/** Sends a message to one agent through Claude. The box stays disabled while it sends and says so when it fails. */
export function AgentMessageBox({ threadId, agent, onSent }: { threadId: string; agent: AgentRowData; onSent: (message: ThreadAgentMessage) => void }) {
    const [text, setText] = useState('');
    const [isSending, setIsSending] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (agent.status !== 'running') {
        return (
            <p className="border-t border-hair px-5 py-3 text-[12.5px] text-muted" data-testid="agent-message-closed">
                This {agent.kind === 'workflow' ? 'workflow' : 'subagent'} {ENDED[agent.status]}
            </p>
        );
    }

    const submit = async () => {
        const message = text.trim();

        if (message === '' || isSending) {
            return;
        }

        if (message.length > MAX_LENGTH) {
            setError('The message must not be longer than 5,000 characters.');

            return;
        }

        setIsSending(true);
        setError(null);

        try {
            const response = await fetch(store.url({ thread: threadId, agent: agent.id }), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ message }),
            });
            const body = (await response.json().catch(() => ({}))) as Partial<ThreadAgentMessage> & { message?: string };

            if (!response.ok) {
                setError(body.message ?? 'The message was not sent. Try again.');

                return;
            }

            onSent({ id: body.id ?? Date.now(), text: body.text ?? message, authorName: null, sentAt: body.sentAt ?? new Date().toISOString(), forwardedAt: body.forwardedAt ?? null });
            setText('');
        } catch {
            setError('The message was not sent. Check the connection and try again.');
        } finally {
            setIsSending(false);
        }
    };

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                void submit();
            }}
            className="px-5 pt-1 pb-4"
            data-testid="agent-message-form"
        >
            <div className="mx-auto max-w-[760px] rounded-[12px] border border-hair-strong bg-panel focus-within:border-accent">
                <textarea
                    rows={2}
                    value={text}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                            event.preventDefault();
                            void submit();
                        }
                    }}
                    readOnly={isSending}
                    placeholder={`Message this ${agent.kind === 'workflow' ? 'workflow' : 'subagent'}`}
                    aria-label={`Message this ${agent.kind === 'workflow' ? 'workflow' : 'subagent'}`}
                    aria-invalid={error !== null || undefined}
                    aria-describedby={`agent-message-note-${agent.id}`}
                    className="block w-full resize-none bg-transparent px-3.5 pt-3 text-[13.5px] text-body outline-none placeholder:text-faint max-sm:text-[16px]"
                    data-testid="agent-message-input"
                />
                <div className="flex items-center gap-2 px-3 pb-2.5">
                    {error === null ? (
                        <p id={`agent-message-note-${agent.id}`} className="flex-1 text-[12px] text-muted">
                            Yak passes your message on.
                        </p>
                    ) : (
                        <p id={`agent-message-note-${agent.id}`} role="alert" className="flex-1 text-[12px] text-fail" data-testid="agent-message-error">
                            {error}
                        </p>
                    )}
                    <Button type="submit" variant="primary" className="h-8" pending={isSending} disabled={text.trim() === ''} data-testid="agent-message-send">
                        Send
                    </Button>
                </div>
            </div>
        </form>
    );
}
