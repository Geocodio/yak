import { Button, Textarea } from '@geocodio/console-ui';
import { useId, useState } from 'react';
import type { FeedbackItem } from '@/types/feedback';
import { ErrorLine } from '../ReviewParts';
import { nameIn } from './feedbackWords';

/** What a person typed, and the text that stood here when they began. */
type Draft = { text: string; base: string };

const draftKey = (threadId: string, key: string) => `feedback-reply:${threadId}:${key}`;

/** The browser can refuse storage; the text then only lives as long as the page. */
function storedDraft(name: string): Draft | null {
    try {
        return JSON.parse(window.sessionStorage.getItem(name) ?? 'null') as Draft | null;
    } catch {
        return null;
    }
}

function storeDraft(name: string, draft: Draft | null): void {
    try {
        if (draft === null) {
            window.sessionStorage.removeItem(name);
        } else {
            window.sessionStorage.setItem(name, JSON.stringify(draft));
        }
    } catch {
        // Kept in the page only.
    }
}

/**
 * The text of a reply that goes out under the person's own name. What they typed stays in this browser tab until GitHub
 * has it, also while they connect their account. When the text here changes meanwhile, they choose which one stays.
 */
export function FeedbackReply({ threadId, item, canSendAsPerson, connectGitHubUrl, onSend }: { threadId: string; item: FeedbackItem; canSendAsPerson: boolean; connectGitHubUrl: string; onSend: (body: string) => Promise<boolean> }) {
    const id = useId();
    const name = draftKey(threadId, item.key);
    const current = item.reply?.body ?? '';
    const [draft, setDraft] = useState(() => storedDraft(name));
    const text = draft?.text ?? current;
    const isOutdated = draft !== null && draft.base !== current && draft.text !== current;
    const [isCopied, setIsCopied] = useState(false);
    const isFailed = item.state === 'not_posted';
    const keep = (next: Draft | null) => {
        setDraft(next);
        storeDraft(name, next);
    };
    const send = async () => {
        if (await onSend(text)) {
            keep(null);
        }
    };
    const label = isOutdated ? 'Your own text. The reply here changed since you wrote it.' : isFailed || item.reply?.isFromYak === false ? 'Your reply' : item.reply !== null ? 'Yak wrote an answer. Change it, or send it as you.' : `Your reply to ${nameIn(item.author)}`;

    return (
        <div data-testid={`feedback-reply-${item.key}`}>
            {isFailed && <ErrorLine tip={item.reply?.error == null ? null : { title: 'GitHub said', text: item.reply.error }} testId={`feedback-reply-failed-${item.key}`}>GitHub did not take your reply. Your text is still here.</ErrorLine>}
            <label htmlFor={id} className="mb-1.5 block text-[13px] text-muted">{label}</label>
            <Textarea id={id} rows={3} maxLength={10000} className="w-full" value={text} onChange={(event) => keep({ text: event.target.value, base: draft?.base ?? current })} data-testid={`feedback-reply-text-${item.key}`} />
            <div className="mt-2 flex flex-wrap items-center gap-2">
                {canSendAsPerson ? (
                    <Button variant="primary" className="max-sm:h-11" disabled={text.trim() === ''} onClick={() => void send()} data-testid={`feedback-send-${item.key}`}>{isFailed ? 'Try again' : 'Send as you'}</Button>
                ) : (
                    <Button variant="primary" className="max-sm:h-11" onClick={() => window.location.assign(connectGitHubUrl)} data-testid={`feedback-connect-${item.key}`}>Connect GitHub to send</Button>
                )}
                {isOutdated && <Button variant="tertiary" className="max-sm:h-11" onClick={() => keep(null)} data-testid={`feedback-newer-${item.key}`}>Use the new reply</Button>}
                {isFailed && <Button variant="tertiary" className="max-sm:h-11" onClick={() => { void navigator.clipboard?.writeText(text); setIsCopied(true); }} data-testid={`feedback-copy-${item.key}`}>{isCopied ? 'Copied' : 'Copy the text'}</Button>}
            </div>
            {!canSendAsPerson && <p className="m-0 mt-2 text-[12.5px] leading-[18px] text-muted">A reply goes out under your own name. Your text stays here while you connect.</p>}
        </div>
    );
}
