import { Link } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { ArrowRight } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Prose } from '@/components/Prose';
import { formatMoment } from '@/components/accounts/routing/routes';
import { claudeAccounts } from '@/routes/settings';
import { renderStreamingMarkdown } from '@/threads/streaming/streamingMarkdown';
import type { AskMessage, AskSetup, StartedThread } from '@/types/ask';
import { Trail } from './AskLandscape';
import { askAgain, closeDraft, dropUnsent, editWork, openDraft, sendAgain, startThread, stopQuestion, type ThreadDraft, type Unsent } from './askStore';
import { isOpen } from './progress';
import { ThreadDraftForm } from './ThreadDraftForm';

const SLOW_MS = 15_000;
/** A first line that fits on a line or two reads as the answer; a longer one is a paragraph. */
const HEADLINE_CHARACTERS = 110;
const TEXT_BUTTON = 'cursor-pointer rounded-[3px] text-[12.5px] text-muted underline decoration-hair-strong underline-offset-[3px] hover:text-body max-lg:min-h-10';
const DOT: Record<string, string> = { ok: 'bg-ok', info: 'bg-info', warn: 'bg-warn', bad: 'bg-fail' };
const LABEL: Record<string, string> = { ok: 'text-ok', warn: 'text-warn', bad: 'text-fail' };

function Question({ text }: { text: string }) {
    return <h3 className="text-[14.5px] leading-relaxed font-normal whitespace-pre-line break-words text-muted">{text}</h3>;
}

function Answer({ html, text }: { html: string; text: string }) {
    const hasHeadline = [...(text.trim().split('\n')[0] ?? '')].length <= HEADLINE_CHARACTERS;

    return <Prose html={html} className={cn('ask-answer', hasHeadline && 'ask-headline')} />;
}

function Trouble({ children, actions }: { children: ReactNode; actions: ReactNode }) {
    return (
        <div role="alert" className="mt-1.5 flex flex-col items-start gap-2.5 rounded-card border border-hair bg-fail-soft px-3.5 py-3 text-[13.5px]" data-testid="ask-trouble">
            <p>{children}</p>
            <div className="flex flex-wrap items-center gap-x-4 gap-y-1">{actions}</div>
        </div>
    );
}

function Working({ message, isFirst }: { message: AskMessage; isFirst: boolean }) {
    const [isSlow, setIsSlow] = useState(false);
    const [isStopping, setIsStopping] = useState(false);
    const step = message.activity ?? (message.state === 'running' ? 'Thinking' : isFirst ? 'Starting' : 'Waiting for the question before this one');
    const length = message.answer?.length ?? 0;

    useEffect(() => {
        setIsSlow(false);
        const timer = setTimeout(() => setIsSlow(true), SLOW_MS);

        return () => clearTimeout(timer);
    }, [step, length]);

    return (
        <div className="mt-1" data-testid="ask-working">
            {isFirst && <Trail />}
            <p className="flex items-baseline gap-3 text-[13px] text-muted">
                <span role="status">{step}{isSlow && '. This is slower than usual.'}</span>
                <button type="button" disabled={isStopping} className={cn(TEXT_BUTTON, 'ml-auto')} onClick={() => { setIsStopping(true); void stopQuestion(message).then((isStopped) => setIsStopping(isStopped)); }} data-testid="ask-stop">{isStopping ? 'Stopping' : 'Stop'}</button>
            </p>
        </div>
    );
}

export function ThreadLine({ thread }: { thread: StartedThread }) {
    return (
        <Link href={thread.url} className="mt-2 flex min-h-10 items-center gap-2.5 rounded-control bg-accent-soft px-3 py-2 text-[14px] font-medium hover:bg-accent-tint-strong" data-testid="ask-thread">
            <span className={cn('size-2 shrink-0 rounded-pill', DOT[thread.tone] ?? 'bg-hair-strong')} aria-hidden="true" />
            <span className="min-w-0 flex-1 truncate">{thread.title}</span>
            <span className={cn('shrink-0 text-[12.5px]', LABEL[thread.tone] ?? 'text-muted')}>{thread.label}</span>
        </Link>
    );
}

/** One question with everything that can come of it. */
export function Exchange({ message, draft, setup, isFirstOpen }: { message: AskMessage; draft: ThreadDraft | undefined; setup: AskSetup | null; isFirstOpen: boolean }) {
    const text = message.answer ?? '';
    const html = message.answerHtml ?? (text === '' ? '' : renderStreamingMarkdown(text));
    const askAgainButton = (label: string) => <button type="button" className={TEXT_BUTTON} onClick={() => askAgain(message)} data-testid="ask-again">{label}</button>;

    return (
        <article id={`ask-${message.id}`} className="ask-exchange" data-testid="ask-exchange" data-state={message.state}>
            <Question text={message.question} />
            {html !== '' && <Answer html={html} text={text} />}
            {isOpen(message) && <Working message={message} isFirst={isFirstOpen} />}
            {message.state === 'failed' && (
                <Trouble actions={
                    <>
                        <Button variant="secondary" onClick={() => askAgain(message)} data-testid="ask-again">Try again</Button>
                        {message.isAccountProblem && <Link href={claudeAccounts.url()} className={cn(TEXT_BUTTON, 'inline-flex items-center')}>Pick another account</Link>}
                    </>
                }>
                    {message.failure ?? 'No answer came back.'} {message.retryAt !== null && `It works again ${formatMoment(message.retryAt)}. `}Your question is still here.
                </Trouble>
            )}
            {message.state === 'stopped' && <p className="mt-1 flex items-baseline gap-3 text-[13px] text-muted">Stopped. {askAgainButton('Ask again')}</p>}
            {message.thread !== null && <ThreadLine thread={message.thread} />}
            {message.state === 'answered' && message.answer === null && message.thread === null && <p className="mt-1 text-[13px] text-muted">Its thread is gone.</p>}
            {message.state === 'answered' && message.answer !== null && draft === undefined && (
                <p className="mt-1.5 flex items-center gap-4 text-[12.5px] text-muted">
                    {message.seconds !== null && <span className="tabular-nums">in {message.seconds.toFixed(1)} s</span>}
                    {message.thread === null && <button type="button" className={cn(TEXT_BUTTON, 'inline-flex items-center gap-1')} onClick={() => openDraft(message)} data-testid="ask-make-thread">Make this a thread <ArrowRight size={12} aria-hidden="true" /></button>}
                </p>
            )}
            {draft !== undefined && message.thread === null && <ThreadDraftForm id={String(message.id)} draft={draft} setup={setup} onStart={() => void startThread(String(message.id), message.id)} onCancel={() => closeDraft(String(message.id))} />}
        </article>
    );
}

/** A question or a piece of work that is still on its way to the server. */
export function UnsentExchange({ entry, draft, setup }: { entry: Unsent; draft: ThreadDraft | undefined; setup: AskSetup | null }) {
    const isThread = entry.kind === 'thread';

    return (
        <article className="ask-exchange" data-testid="ask-unsent" data-state={entry.status}>
            <Question text={entry.text} />
            {entry.status === 'sending' && <div className="mt-1"><Trail /><p role="status" className="text-[13px] text-muted">{isThread ? 'Starting a thread' : 'Sending'}</p></div>}
            {entry.status === 'offline' && <p role="status" className="mt-1 flex items-baseline gap-3 text-[13px] text-muted">Waiting for your connection <button type="button" className={TEXT_BUTTON} onClick={() => dropUnsent(entry.key)}>Do not send</button></p>}
            {entry.status === 'failed' && (
                <Trouble actions={
                    <>
                        <Button variant="secondary" onClick={() => sendAgain(entry)} data-testid="ask-again">Try again</Button>
                        {isThread && <button type="button" className={TEXT_BUTTON} onClick={() => editWork(entry.key)}>Change it</button>}
                        <button type="button" className={TEXT_BUTTON} onClick={() => dropUnsent(entry.key)}>Remove</button>
                    </>
                }>
                    {isThread && 'The thread did not start. '}{entry.error}
                </Trouble>
            )}
            {entry.status === 'draft' && draft !== undefined && <ThreadDraftForm id={entry.key} draft={draft} setup={setup} onStart={() => void startThread(entry.key)} onCancel={() => dropUnsent(entry.key)} />}
        </article>
    );
}
