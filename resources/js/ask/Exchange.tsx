import { Link } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { ArrowRight, ImageOff, MessagesSquare } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { MessageWithAttachments } from '@/components/attachments/Attachments';
import { findTokens } from '@/components/attachments/attachmentTokens';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { Prose } from '@/components/Prose';
import { formatMoment } from '@/components/accounts/routing/routes';
import { claudeAccounts } from '@/routes/settings';
import { renderStreamingMarkdown } from '@/threads/streaming/streamingMarkdown';
import type { AskMessage, AskPicture, AskSetup, StartedThread } from '@/types/ask';
import type { AttachmentData, MediaItem } from '@/types/tasks';
import { Trail } from './AskLandscape';
import { askAgain, closeDraft, dropUnsent, editWork, openDraft, putWorkAway, sendAgain, startThread, stopQuestion, writeAgain, type ThreadDraft, type Unsent } from './askStore';
import { answerParts } from './askText';
import { isCalm, SOFT_SPRING } from './motion';
import { Picture } from './Picture';
import { isOpen } from './progress';
import { ThreadDraftForm } from './ThreadDraftForm';
import { YakHead } from './YakHead';

const SLOW_MS = 15_000;
const TEXT_BUTTON = 'cursor-pointer rounded-[3px] text-[12.5px] text-muted underline decoration-hair-strong underline-offset-[3px] hover:text-body max-lg:min-h-10';
const DOT: Record<string, string> = { ok: 'bg-ok', info: 'bg-info', warn: 'bg-warn', bad: 'bg-fail' };
const LABEL: Record<string, string> = { ok: 'text-ok', warn: 'text-warn', bad: 'text-fail', info: 'text-info' };

function Question({ text, attachments = [] }: { text: string; attachments?: AttachmentData[] }) {
    const [shown, setShown] = useState<{ media: MediaItem[]; index: number } | null>(null);
    const words: ReactNode[] = [];
    let end = 0;

    for (const token of findTokens(text, new Set(attachments.map(({ reference }) => reference ?? '')))) {
        words.push(text.slice(end, token.start), <span key={token.start} className="attachment-ref cursor-pointer" data-attachment-ref={token.ref}>{text.slice(token.start, token.end)}</span>);
        end = token.end;
    }
    words.push(text.slice(end));

    return (
        <div className="ask-question" data-testid="ask-question">
            <MessageWithAttachments attachments={attachments} onOpenMedia={(media, index) => setShown({ media, index })}>
                <h3 className="ml-auto w-fit max-w-[85%] rounded-2xl rounded-br-[4px] border border-[var(--accent-edge)] bg-[var(--accent-tint-strong)] px-3.5 py-2 text-[14.5px] leading-relaxed font-normal whitespace-pre-line [overflow-wrap:anywhere]">{words}</h3>
            </MessageWithAttachments>
            {shown !== null && <MediaLightbox media={shown.media} index={shown.index} onIndexChange={(index) => setShown({ ...shown, index })} onOpenChange={(isOpen) => !isOpen && setShown(null)} />}
        </div>
    );
}

/** What comes of a question, on the side of the yak. The yak moves while it works on it. */
function Reply({ isWorking, children }: { isWorking: boolean; children: ReactNode }) {
    return (
        <div className="mt-4 flex gap-3" data-testid="ask-reply">
            <YakHead mood={{ working: isWorking }} isStill={!isWorking} className="h-8 w-6 shrink-0 overflow-visible" />
            <div className="min-w-0 flex-1">{children}</div>
        </div>
    );
}

/** Where a picture stands before its size is known: Yak still writes. */
const UNKNOWN_SIZE = { isDrawing: true, width: 640, height: 280 };

function Answer({ html, pictures, isWriting }: { html: string; pictures: AskPicture[]; isWriting: boolean }) {
    return answerParts(html).map((part, index) => {
        if ('html' in part) {
            return <Prose key={index} html={part.html} isStreaming={isWriting} className="ask-answer" />;
        }
        const picture = pictures.find(({ id }) => id === part.pictureId);

        if (picture !== undefined) {
            return <Picture key={index} picture={picture} />;
        }

        return isWriting ? <PictureToCome key={index} title={part.title} /> : <p key={index} className="my-3.5 flex items-center gap-2.5 rounded-xl border border-hair bg-panel px-4 py-3 text-[13px] text-muted" data-testid="ask-picture-gone"><ImageOff size={14} className="shrink-0" aria-hidden="true" />The picture “{part.title}” is gone. Yak deleted it with its question.</p>;
    });
}

/** Keeps the place of a picture until the page knows it. */
function PictureToCome({ title }: { title: string }) {
    return (
        <figure className="my-3.5" data-testid="ask-picture-to-come">
            <div className="grid w-full content-center justify-items-center rounded-xl border border-hair bg-panel" style={{ aspectRatio: `${UNKNOWN_SIZE.width} / ${UNKNOWN_SIZE.height}` }}><span className="w-3/5"><Trail /></span></div>
            <figcaption className="mt-1.5 text-[12.5px] leading-snug text-muted">{title}</figcaption>
        </figure>
    );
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
                <span role="status" className="text-body">{step}{isSlow && '. This is slower than usual.'}</span>
                <button type="button" disabled={isStopping} className={cn(TEXT_BUTTON, 'ml-auto')} onClick={() => { setIsStopping(true); void stopQuestion(message).then((isStopped) => setIsStopping(isStopped)); }} data-testid="ask-stop">{isStopping ? 'Stopping' : 'Stop'}</button>
            </p>
        </div>
    );
}

/** The row of a thread. One that started just now settles in where its form was. */
function ThreadLine({ thread, hasJustStarted }: { thread: StartedThread; hasJustStarted: boolean }) {
    const row = useRef<HTMLAnchorElement>(null);

    useLayoutEffect(() => {
        if (hasJustStarted && !isCalm()) {
            row.current?.animate([{ opacity: 0, transform: 'scale(1.03)' }, { opacity: 1, transform: 'none' }], { duration: 480, easing: SOFT_SPRING });
        }
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- it moves once, when it comes
    }, []);

    return (
        <Link ref={row} href={thread.url} className="mt-3 flex items-center gap-3 rounded-xl border border-hair bg-panel px-3.5 py-3 transition-[border-color,transform] duration-150 hover:-translate-y-px hover:border-[var(--accent-edge)] motion-reduce:transition-none" data-testid="ask-thread">
            <span className="grid size-7 shrink-0 place-items-center rounded-[9px] bg-accent-soft text-accent-text" aria-hidden="true"><MessagesSquare size={14} /></span>
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[14px] leading-snug font-semibold">{thread.title}</span>
                <span className="block truncate text-[12.5px] leading-snug text-muted">{[thread.repo, thread.isPrivate ? 'only you' : 'your team'].filter(Boolean).join(' · ')}</span>
            </span>
            <span className={cn('inline-flex shrink-0 items-center gap-1.5 text-[12.5px]', LABEL[thread.tone] ?? 'text-muted')}><span className={cn('size-[7px] rounded-pill', DOT[thread.tone] ?? 'bg-hair-strong')} aria-hidden="true" />{thread.label}</span>
        </Link>
    );
}

/** One question with everything that can come of it. */
export function Exchange({ message, pictures, draft, setup, isFirstOpen }: { message: AskMessage; /** Of the whole conversation: an answer can show an earlier picture again. */ pictures: AskPicture[]; draft: ThreadDraft | undefined; setup: AskSetup | null; isFirstOpen: boolean }) {
    const text = message.answer ?? '';
    const hadNoThread = useRef(message.thread === null);
    const html = message.answerHtml ?? (text === '' ? '' : renderStreamingMarkdown(text));
    const askAgainButton = (label: string) => <button type="button" className={TEXT_BUTTON} onClick={() => askAgain(message)} data-testid="ask-again">{label}</button>;

    return (
        <article id={`ask-${message.id}`} className="ask-exchange" data-testid="ask-exchange" data-state={message.state}>
            <Question text={message.question} attachments={message.attachments} />
            <Reply isWorking={isOpen(message) && isFirstOpen}>
                {html !== '' && <Answer html={html} pictures={pictures} isWriting={isOpen(message)} />}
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
                {message.thread !== null && <ThreadLine thread={message.thread} hasJustStarted={hadNoThread.current} />}
                {message.state === 'answered' && message.answer === null && message.thread === null && <p className="mt-1 text-[13px] text-muted">Its thread is gone.</p>}
                {message.state === 'answered' && message.answer !== null && draft === undefined && (
                    <p className="mt-1.5 flex items-center gap-4 text-[12.5px] text-muted">
                        {message.seconds !== null && <span className="tabular-nums">in {message.seconds.toFixed(1)} s</span>}
                        {message.thread === null && <button type="button" className={cn(TEXT_BUTTON, 'inline-flex items-center gap-1')} onClick={() => openDraft(message)} data-testid="ask-make-thread">Make this a thread <ArrowRight size={12} aria-hidden="true" /></button>}
                    </p>
                )}
                {draft !== undefined && message.thread === null && <ThreadDraftForm id={String(message.id)} draft={draft} setup={setup} sensitiveConnections={message.sensitiveConnections} onStart={() => void startThread(String(message.id), message.id)} onCancel={() => closeDraft(String(message.id))} />}
            </Reply>
        </article>
    );
}

/** A question or a piece of work that is still on its way to the server. */
export function UnsentExchange({ entry, draft, setup }: { entry: Unsent; draft: ThreadDraft | undefined; setup: AskSetup | null }) {
    const isThread = entry.kind === 'thread';

    return (
        <article className="ask-exchange" data-testid="ask-unsent" data-state={entry.status}>
            <Question text={entry.text} attachments={entry.attachments} />
            <Reply isWorking={entry.status === 'sending'}>
                {entry.status === 'sending' && <div className="mt-1"><Trail /><p role="status" className="text-[13px] text-muted">{isThread ? 'Starting a thread' : 'Sending'}</p></div>}
                {entry.status === 'offline' && <p role="status" className="mt-1 flex items-baseline gap-3 text-[13px] text-muted">Waiting for your connection <button type="button" className={TEXT_BUTTON} onClick={() => dropUnsent(entry.key)}>Do not send</button></p>}
                {entry.status === 'failed' && (
                    <Trouble actions={
                        <>
                            {entry.isLost ? <Button variant="secondary" onClick={() => writeAgain(entry)} data-testid="ask-write-again">Write it again</Button> : <Button variant="secondary" onClick={() => sendAgain(entry)} data-testid="ask-again">Try again</Button>}
                            {isThread && !entry.isLost && <button type="button" className={TEXT_BUTTON} onClick={() => editWork(entry.key)}>Change it</button>}
                            <button type="button" className={TEXT_BUTTON} onClick={() => dropUnsent(entry.key)}>Remove</button>
                        </>
                    }>
                        {isThread && 'The thread did not start. '}{entry.error}
                    </Trouble>
                )}
                {entry.status === 'draft' && (draft === undefined || entry.isPutAway) && (
                    <p className="mt-1 flex items-baseline gap-3 text-[13px] text-muted" data-testid="ask-put-away">
                        Not a thread yet
                        <button type="button" className={TEXT_BUTTON} onClick={() => editWork(entry.key)}>Go on</button>
                        <button type="button" className={TEXT_BUTTON} onClick={() => dropUnsent(entry.key)}>Remove</button>
                    </p>
                )}
                {entry.status === 'draft' && !entry.isPutAway && draft !== undefined && <ThreadDraftForm id={entry.key} draft={draft} setup={setup} onStart={() => void startThread(entry.key)} onCancel={() => putWorkAway(entry.key)} />}
            </Reply>
        </article>
    );
}
