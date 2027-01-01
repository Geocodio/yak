import { Link, router } from '@inertiajs/react';
import { Button, Kbd, Skeleton, cn } from '@geocodio/console-ui';
import { Plus, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, type MouseEvent as ReactMouseEvent, type RefObject } from 'react';
import { flushSync } from 'react-dom';
import { AttachButton, AttachmentDropOverlay, DraftAttachments } from '@/components/attachments/Attachments';
import { AttachmentTextarea, type AttachmentTextareaHandle } from '@/components/attachments/AttachmentTextarea';
import { useAttachmentDraft } from '@/components/attachments/useAttachmentDraft';
import { Land } from '@/land/Land';
import { askPlace } from '@/land/landShape';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { isPageBlocked } from '@/commandPalette/ShortcutListener';
import { useKeyboardOffset } from '@/lib/useKeyboardOffset';
import { claudeAccounts } from '@/routes/settings';
import { ask, closeConversation, draftWork, fillTaken, readAgain, useAsk, type AskPage, type Upload } from './askStore';
import { dayLabel, isWork, shortAnswer } from './askText';
import { Exchange, UnsentExchange } from './Exchange';
import { isCalm, SOFT_SPRING } from './motion';
import { currentPage } from './page';
import { isOpen as isMessageOpen } from './progress';

const NEAR_END = 80;

/** Everything in the log glides from where it was when a question, an answer or a form comes or goes. */
function useGlide(log: RefObject<HTMLDivElement | null>, scroller: RefObject<HTMLDivElement | null>, shape: string): void {
    const tops = useRef(new Map<Element, number>());
    const shown = useRef(shape);

    useLayoutEffect(() => {
        const next = new Map([...(log.current?.children ?? [])].map((child) => [child, (child as HTMLElement).offsetTop - (scroller.current?.scrollTop ?? 0)]));

        if (shown.current !== shape && !isCalm()) {
            next.forEach((top, child) => {
                const by = (tops.current.get(child) ?? top) - top;

                if (!tops.current.has(child)) {
                    child.animate([{ opacity: 0 }, { opacity: 1 }], { duration: 260, easing: 'ease-out' });
                } else if (Math.abs(by) > 1) {
                    child.animate([{ transform: `translateY(${by}px)` }, { transform: 'none' }], { duration: 520, easing: SOFT_SPRING });
                }
            });
        }
        shown.current = shape;
        tops.current = next;
    });
}

function Composer({ hasNoAccount, isOnline, onSent }: { hasNoAccount: boolean; isOnline: boolean; onSent: () => void }) {
    const field = useRef<HTMLTextAreaElement>(null);
    const { fill } = useAsk();
    const editor = useRef<AttachmentTextareaHandle>(null);
    const [text, setText] = useState(keptText);
    const attached = useAttachmentDraft({ onAdd: (added) => editor.current?.insertTokens(added) });
    const { items, add, adopt } = attached;
    const toAdopt = useRef(keptFiles);
    const [page] = useState<AskPage>(currentPage);
    const [seesPage, setSeesPage] = useState(true);

    useEffect(() => {
        keptText = text;
        keptFiles = items.map(({ file, ref }) => ({ file, ref }));
    }, [text, items]);

    useEffect(() => {
        field.current?.focus({ preventScroll: true });
        field.current?.setSelectionRange(field.current.value.length, field.current.value.length);
    }, []);

    useEffect(() => {
        if (toAdopt.current.length === 0 && fill === null) {
            return;
        }
        // The kept files go first, because the new ones are numbered after them.
        const frame = requestAnimationFrame(() => {
            adopt(toAdopt.current);
            toAdopt.current = [];

            if (fill !== null) {
                fillTaken();
                // The labels of the files go in after this text.
                flushSync(() => setText((typed) => [typed.trim(), fill.text].filter(Boolean).join(' ')));
                field.current?.focus({ preventScroll: true });
                field.current?.setSelectionRange(field.current.value.length, field.current.value.length);
                void add(fill.files);
            }
        });

        return () => cancelAnimationFrame(frame);
    }, [fill, add, adopt]);

    const send = (deliver: (text: string, page: AskPage | null, files: Upload[]) => unknown) => {
        if (text.trim() === '') {
            return;
        }
        deliver(text, seesPage ? page : null, items.map(({ file, ref }) => ({ file, ref })));
        setText('');
        attached.clear();
        setSeesPage(true);
        field.current?.focus();
        onSent();
    };

    return (
        <form
            className="ask-composer relative rounded-[14px] border border-hair-strong bg-panel px-5 pt-3.5 pb-3 focus-within:border-accent"
            data-testid="ask-composer"
            {...attached.dropzoneProps}
            onSubmit={(event) => {
                event.preventDefault();
                send(ask);
            }}
        >
            <AttachmentDropOverlay draft={attached} />
            <AttachmentTextarea
                ref={editor}
                inputRef={field}
                draft={attached}
                value={text}
                rows={1}
                maxLength={8000}
                aria-label="Ask Yak"
                placeholder="Ask, or think out loud"
                enterKeyHint="send"
                onValueChange={setText}
                onPaste={attached.onPaste}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                        event.preventDefault();
                        send(ask);
                    }
                }}
                className="ask-field max-h-[30dvh] min-h-0 w-full resize-none rounded-none border-0 px-0 py-0 text-[18px] leading-relaxed shadow-none outline-none placeholder:text-muted hover:border-0 focus:shadow-none focus:ring-0"
                data-testid="ask-field"
            />
            <div className="-mx-3"><DraftAttachments draft={attached} errors={{}} progress={null} /></div>
            {!isOnline && <p role="status" className="mt-1 text-[12.5px] text-muted" data-testid="ask-offline">You are offline. Yak sends your question when you are back.</p>}
            <div className="mt-1.5 flex min-h-8 items-center gap-x-3 text-[12.5px] text-muted">
                <AttachButton draft={attached} size={16} className="-ml-2 size-8 shrink-0 text-muted hover:text-body max-lg:size-10" />
                {seesPage ? (
                    <span className="flex min-w-0 items-center gap-1">
                        <span className="truncate" data-testid="ask-sees">Sees {page.title}</span>
                        <button type="button" onClick={() => setSeesPage(false)} aria-label="Ask without this page" title="Ask without this page" className="grid size-6 shrink-0 cursor-pointer place-items-center rounded-control hover:bg-panel-2 hover:text-body max-lg:size-10" data-testid="ask-sees-off"><X size={12} aria-hidden="true" /></button>
                    </span>
                ) : (
                    <button type="button" onClick={() => setSeesPage(true)} className="flex min-h-6 shrink-0 cursor-pointer items-center gap-1 rounded-control hover:text-body" data-testid="ask-sees-on"><Plus size={12} aria-hidden="true" />Add this page</button>
                )}
                {hasNoAccount && <Link href={claudeAccounts.url()} className="shrink-0 rounded-[3px] text-fail underline decoration-hair-strong underline-offset-[3px] hover:text-body" data-testid="ask-account">No Claude account</Link>}
                <span className="ml-auto flex shrink-0 gap-2">
                    {isWork(text) && <Button type="button" variant="secondary" onClick={() => send(draftWork)} data-testid="ask-start-thread">Start a thread</Button>}
                    <Button type="submit" variant="primary" disabled={text.trim() === ''}>Ask</Button>
                </span>
            </div>
        </form>
    );
}

/** What was typed stays when the conversation closes halfway. */
let keptText = '';
let keptFiles: Upload[] = [];

/** A click on a link in an answer to a page of Yak stays in the app. Every other link here says itself what it does. */
function followInside(event: ReactMouseEvent): void {
    const link = (event.target as Element).closest<HTMLAnchorElement>('.ask-answer a');

    if (event.defaultPrevented || link === null || link.origin !== window.location.origin || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
    }
    event.preventDefault();
    router.visit(link.href);
}

/** The one long conversation of this person, behind the page. */
export function AskConversation({ isClosing }: { isClosing: boolean }) {
    const { load, messages, setup, unsent, drafts, reveal, isOnline } = useAsk();
    const log = useRef<HTMLDivElement>(null);
    const scroller = useRef<HTMLDivElement>(null);
    const isAtEnd = useRef(true);
    const keyboard = useKeyboardOffset();
    const isThinking = messages.some((message) => message.state === 'running') || unsent.some((entry) => entry.status === 'sending');
    const pictures = messages.flatMap((message) => message.pictures);
    const firstOpenId = messages.find(isMessageOpen)?.id;
    const shape = [...messages.map((message) => `${message.id}${message.state}${message.thread?.id ?? ''}`), ...unsent.map((entry) => entry.key + entry.status), ...Object.keys(drafts)].join();
    const isFirstTime = load === 'ready' && messages.length === 0 && unsent.length === 0;
    const lastEnded = messages.filter((message) => !isMessageOpen(message)).at(-1);
    const revealId = reveal?.id;
    const revealTurn = reveal?.turn;
    useGlide(log, scroller, shape);

    // New text keeps the end in view, unless the person scrolled up to read.
    useLayoutEffect(() => {
        if (isAtEnd.current && scroller.current !== null) {
            scroller.current.scrollTop = scroller.current.scrollHeight;
        }
        // Not when a draft changes: a person who types in one further up stays there.
    }, [messages, unsent, load]);

    useLayoutEffect(() => {
        const found = revealId === undefined ? null : document.getElementById(`ask-${revealId}`);

        if (found !== null) {
            isAtEnd.current = false;
            found.scrollIntoView({ block: 'center' });
            found.classList.remove('is-found');
            void found.offsetWidth;
            found.classList.add('is-found');
        }
    }, [revealId, revealTurn, load]);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !event.defaultPrevented && !event.isComposing && !isPageBlocked()) {
                event.preventDefault();
                closeConversation();
            }
        };
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    const entrance = useContentEntrance(load === 'loading' && messages.length === 0);
    let day: string | null = null;

    return (
        <section aria-label="Your conversation with Yak" inert={isClosing} className="ask-room absolute inset-0 flex flex-col overflow-hidden bg-paper" style={{ paddingBottom: keyboard > 0 ? `${keyboard + 8}px` : undefined }} data-testid="ask-conversation">
            <Land place={askPlace} isPassing={isThinking} testId="ask-land" />
            <div
                ref={scroller}
                className="relative min-h-0 flex-1 overflow-y-auto overscroll-contain pt-[env(safe-area-inset-top)] outline-none"
                tabIndex={0}
                role="region"
                aria-label="Questions and answers"
                onScroll={(event) => {
                    const { scrollHeight, scrollTop, clientHeight } = event.currentTarget;
                    isAtEnd.current = scrollHeight - scrollTop - clientHeight < NEAR_END;
                }}
                onClick={followInside}
            >
                <div ref={log} className={cn('mx-auto flex min-h-full w-full max-w-[680px] flex-col justify-end gap-8 px-6 pt-10 pb-7', entrance)} data-testid="ask-log">
                    {load === 'loading' && messages.length === 0 && (
                        <div role="status" aria-label="Loading the conversation" className="flex flex-col gap-3" data-testid="ask-loading">
                            {['w-1/3', 'w-3/4', 'w-11/12', 'w-1/2'].map((width) => <Skeleton key={width} className={cn('h-4', width)} />)}
                        </div>
                    )}
                    {load === 'failed' && (
                        <div role="alert" className="flex flex-col items-start gap-3 text-[14px]" data-testid="ask-load-failed">
                            <p>Yak could not load the conversation. You can still ask.</p>
                            <Button variant="secondary" onClick={readAgain}>Try again</Button>
                        </div>
                    )}
                    {isFirstTime && (
                        <div data-testid="ask-first-time">
                            <h2 className="text-[22px] font-medium">Ask something small.</h2>
                            <p className="mt-1.5 text-[15px] leading-relaxed text-muted">A quick question, half an idea, a fact to check. When it turns into real work, Yak starts a thread.</p>
                        </div>
                    )}
                    {messages.map((message) => {
                        const next = dayLabel(message.askedAt, Date.now()) ?? 'Today';
                        const isNewDay = next !== day && !(day === null && next === 'Today');
                        day = next;

                        return (
                            <div key={message.id} className="flex flex-col gap-6">
                                {isNewDay && <h2 className="text-[13px] font-medium text-muted" data-testid="ask-day">{next}</h2>}
                                <Exchange message={message} pictures={pictures} draft={drafts[message.id]} setup={setup} isFirstOpen={message.id === firstOpenId} />
                            </div>
                        );
                    })}
                    {unsent.map((entry) => <UnsentExchange key={entry.key} entry={entry} draft={drafts[entry.key]} setup={setup} />)}
                </div>
            </div>
            <div className="relative mx-auto w-full max-w-[728px] shrink-0 px-3 pb-4 sm:px-6">
                <Composer hasNoAccount={setup !== null && setup.accountName === null} isOnline={isOnline} onSent={() => { isAtEnd.current = true; }} />
            </div>
            <p className="sr-only" role="status">{lastEnded === undefined || isMessageOpen(messages.at(-1) ?? lastEnded) ? '' : lastEnded.state === 'answered' ? `Yak answered: ${shortAnswer(lastEnded.answer ?? '')}` : ''}</p>
            {keyboard === 0 && (
                <button type="button" onClick={closeConversation} aria-label="Back to the page" className="ask-back relative z-20 flex shrink-0 cursor-pointer items-start justify-center" data-testid="ask-back">
                    <span className="mt-3.5 inline-flex h-8 items-center gap-2 rounded-control border border-hair-strong bg-panel px-3 text-[13px] font-medium shadow-card">Back <Kbd keys={['Esc']} className="max-lg:hidden" /></span>
                </button>
            )}
        </section>
    );
}
