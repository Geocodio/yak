import { Button, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Bell, CircleAlert, CircleSlash, Info, Lock, ShieldAlert, ShieldX } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import StepHoldAnswerController from '@/actions/App/Http/Controllers/Threads/StepHoldAnswerController';
import { csrfToken } from '@/lib/csrfToken';
import type { StepHold, StepHoldAnswer } from '@/types/threads';
import { PersonAvatar } from '../environment/PersonAvatar';
import { Timestamp } from '../conversation/Timestamp';
import { HeldCommand } from './HeldCommand';
import { HeldStepRow } from './HeldStepRow';
import { scopeLabel, type HoldReplyAnswer } from './holdReply';
import { ScopeEditor } from './ScopeEditor';

/** `hold_ids` names the open steps the card shows: one answer covers them all, and only them. */
type Body = { answer: HoldReplyAnswer; scope?: string; hold_ids: string[] };
/** How the server took an answer: `taken` is a step someone answered first or a set of open steps that changed, `forbidden` a person who may not answer now. */
type Sent = { kind: 'sent' | 'taken' | 'forbidden' | 'failed' } | { kind: 'invalid'; message: string };
/** Why the card is still open: a send that failed, which Retry repeats, or an answer the server refused, with its reason. */
type Problem = { kind: 'failed' } | { kind: 'invalid'; message: string };

export const EASE_OUT_QUART = 'cubic-bezier(0.165, 0.84, 0.44, 1)';

export const isMotionReduced = (): boolean => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Moves the box from its height before `state` changed to its new height while it fades up, so one view folds into
 * the next; Reduce Motion swaps at once.
 */
function useHeightSwap<Element extends HTMLElement>(state: unknown, durationMs: number) {
    const box = useRef<Element>(null);
    const last = useRef<{ state: unknown; height: number } | null>(null);

    useLayoutEffect(() => {
        const node = box.current;

        if (node === null) {
            return;
        }

        const height = node.offsetHeight;
        const previous = last.current;
        last.current = { state, height };

        if (previous === null || Object.is(previous.state, state) || previous.height === height || isMotionReduced()) {
            return;
        }

        node.style.overflow = 'hidden';
        node.animate([{ height: `${previous.height}px`, opacity: 0.3 }, { height: `${height}px`, opacity: 1 }], { duration: durationMs, easing: EASE_OUT_QUART }).onfinish = () => {
            node.style.overflow = '';
        };
    });

    return box;
}

async function postAnswer(threadId: string, holdId: string, body: Body): Promise<Sent> {
    try {
        const response = await fetch(StepHoldAnswerController.url({ thread: threadId, hold: holdId }), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
            body: JSON.stringify(body),
        });

        if (response.status === 422) {
            const data = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };

            return { kind: 'invalid', message: Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? "Couldn't send" };
        }

        return { kind: response.ok ? 'sent' : response.status === 409 ? 'taken' : response.status === 403 ? 'forbidden' : 'failed' };
    } catch {
        return { kind: 'failed' };
    }
}

function Pill({ kind }: { kind: StepHold['kind'] }) {
    return (
        <span className={cn('inline-flex h-5 shrink-0 items-center rounded-pill px-2 text-[11px] font-medium whitespace-nowrap', kind === 'held' ? 'bg-accent-soft text-accent-text' : 'bg-fail-soft text-fail')} data-testid="held-step-kind">
            {{ held: 'Held', safety_check: 'Safety check', blocked: 'Blocked' }[kind]}
        </span>
    );
}

function Footer({ hold, isReadOnly }: { hold: StepHold; isReadOnly: boolean }) {
    const people = hold.answerers;
    let content: ReactNode = null;

    if (hold.kind === 'blocked') {
        content = (
            <>
                <CircleSlash size={14} className="shrink-0" aria-hidden />
                <b className="font-semibold text-body">Yak skipped this step</b>
            </>
        );
    } else if (hold.isCheckingAccess) {
        content = (
            <>
                <Lock size={14} className="shrink-0" aria-hidden />
                <span className="min-w-0 truncate" data-testid="held-step-checking-access">
                    Checking access
                </span>
            </>
        );
    } else if (hold.notified !== null) {
        content = (
            <>
                <Bell size={14} className="shrink-0" aria-hidden />
                <span className="min-w-0 truncate">
                    Started by {hold.notified.originLabel}
                    {hold.notified.ownerName !== null && ` · ${hold.notified.ownerName} notified`}
                </span>
            </>
        );
    } else if (people.length > 0) {
        content = (
            <>
                {isReadOnly && <Lock size={14} className="shrink-0" aria-hidden />}
                <span className="inline-flex shrink-0 gap-1.5">
                    {people.map((person) => (
                        <PersonAvatar key={person.id ?? person.name} name={person.name} avatarUrl={person.avatarUrl} size={16} colour={person.colour} initials={person.initials} />
                    ))}
                </span>
                <span className="min-w-0 truncate">{people.map((person) => person.firstName).join(', ')} can answer</span>
            </>
        );
    }

    return (
        <div className="flex items-center gap-2 border-t border-hair bg-panel-2 px-3.5 py-[7px] text-[12px] leading-[18px] text-muted" data-testid="held-step-foot">
            {content}
            <span className="flex-1" />
            {hold.createdAt !== null && <Timestamp at={hold.createdAt} className="shrink-0 text-faint" />}
        </div>
    );
}

/** An open held step: what Claude wanted to do, why it waits, and the answers of a person who may give them. */
export function HeldStepCard({ hold, otherHolds = [], isAnnounced = false, isForbidden = false, pending, isEditing, problem, onAnswer, onEdit, onCancelEdit, onRetry }: { hold: StepHold; otherHolds?: StepHold[]; isAnnounced?: boolean; isForbidden?: boolean; pending: HoldReplyAnswer | null; isEditing: boolean; problem: Problem | null; onAnswer: (body: Omit<Body, 'hold_ids'>) => void; onEdit: () => void; onCancelEdit: () => void; onRetry: () => void }) {
    const isSafety = hold.kind !== 'held';
    // The answer covers the other open steps too, so a safety check among them takes Allow similar away.
    const allowsSimilar = hold.kind === 'held' && otherHolds.every((other) => other.kind === 'held');
    const canAnswer = hold.canAnswer && !isForbidden;
    const isAnswerable = canAnswer && hold.kind !== 'blocked';
    const similarButton = useRef<HTMLButtonElement>(null);
    const retryButton = useRef<HTMLButtonElement>(null);
    const slot = useHeightSwap<HTMLDivElement>(isEditing, 200);
    const wasEditing = useRef(isEditing);
    const titleId = `held-step-${hold.id}`;

    useLayoutEffect(() => {
        if (wasEditing.current && !isEditing) {
            similarButton.current?.focus();
        }

        wasEditing.current = isEditing;
    }, [isEditing]);

    useLayoutEffect(() => {
        if (problem?.kind === 'failed') {
            retryButton.current?.focus();
        }
    }, [problem]);

    const button = (answer: HoldReplyAnswer, variant: 'primary' | 'secondary' | 'tertiary', label: string) => (
        <Button key={answer} ref={answer === 'allow_similar' ? similarButton : undefined} variant={variant} pending={pending === answer} disabled={pending !== null} onClick={() => (answer === 'allow_similar' ? onEdit() : onAnswer({ answer }))} data-testid={`held-step-${answer.replaceAll('_', '-')}`}>
            {label}
        </Button>
    );

    return (
        <article role="group" aria-labelledby={titleId} className="row-enter overflow-hidden rounded-card border border-hair bg-panel text-[13px] shadow-card @min-[34rem]:ml-9" data-testid="held-step-card" data-kind={hold.kind}>
            {isAnnounced && (
                <p role="status" className="sr-only">
                    Step held: {hold.title}
                </p>
            )}
            <header className="flex items-center gap-2 px-3.5 pt-3 @max-[34rem]:items-start">
                {isSafety ? <ShieldX size={14} className="shrink-0 text-fail @max-[34rem]:mt-[3px]" aria-hidden /> : <ShieldAlert size={14} className="shrink-0 text-accent-text @max-[34rem]:mt-[3px]" aria-hidden />}
                <h4 id={titleId} title={hold.title} tabIndex={-1} className="m-0 outline-none min-w-0 flex-1 truncate text-[13px] font-semibold text-body @max-[34rem]:line-clamp-2 @max-[34rem]:whitespace-normal">
                    {hold.title}
                </h4>
                <Pill kind={hold.kind} />
            </header>
            <div className="px-3.5 pt-2.5 pb-3.5">
                <HeldCommand command={hold.command} />
                {hold.reason !== null && (
                    <p className="mt-2.5 flex items-start gap-1.5 text-[12.5px] leading-[18px] text-muted" data-testid="held-step-reason">
                        <Info size={13} className="mt-0.5 shrink-0" aria-hidden />
                        <span>{hold.reason}</span>
                    </p>
                )}
                {(hold.resultSaid !== null || hold.source !== null || (hold.kind === 'held' && hold.similarScope !== null && !isEditing)) && (
                    <dl className="mt-2.5 grid grid-cols-[max-content_minmax(0,1fr)] gap-x-3 gap-y-1 text-[12.5px] leading-[18px]" data-testid="held-step-facts">
                        {hold.resultSaid !== null && (
                            <>
                                <dt className="text-muted">Result said</dt>
                                <dd className="m-0 wrap-anywhere text-muted">“{hold.resultSaid}”</dd>
                            </>
                        )}
                        {hold.source !== null && (
                            <>
                                <dt className="text-muted">Source</dt>
                                <dd className="m-0 wrap-anywhere text-body">{hold.source}</dd>
                            </>
                        )}
                        {hold.kind === 'held' && hold.similarScope !== null && !isEditing && (
                            <>
                                <dt className="text-muted">Similar steps</dt>
                                <dd className="m-0 wrap-anywhere text-body">{scopeLabel(hold.similarScope)}</dd>
                            </>
                        )}
                    </dl>
                )}
                {isAnswerable && (
                    <div ref={slot}>
                        {isEditing ? (
                            <ScopeEditor draft={hold.similarScope ?? ''} isPending={pending === 'allow_similar'} onSend={(scope) => onAnswer({ answer: 'allow_similar', scope })} onCancel={onCancelEdit} />
                        ) : (
                            <div className="mt-3.5 flex flex-wrap gap-2 @max-[34rem]:flex-col @max-[34rem]:*:h-11 @max-[34rem]:*:w-full" data-testid="held-step-answers">
                                {allowsSimilar
                                    ? [button('allow_once', 'primary', 'Allow once'), button('allow_similar', 'secondary', 'Allow similar steps in this thread'), button('dont_allow', 'tertiary', "Don't allow")]
                                    : [button('dont_allow', 'primary', "Don't allow"), button('allow_once', 'secondary', 'Allow once')]}
                            </div>
                        )}
                    </div>
                )}
                {problem !== null && (
                    <p role="alert" className="row-enter mt-2.5 flex items-center gap-1.5 text-[12.5px] text-fail" data-testid="held-step-error">
                        <CircleAlert size={14} className="shrink-0" aria-hidden />
                        {problem.kind === 'invalid' ? problem.message : "Couldn't send"}
                        {problem.kind === 'failed' && (
                            <Button ref={retryButton} variant="link" className="ml-1" onClick={onRetry} data-testid="held-step-retry">
                                Retry
                            </Button>
                        )}
                    </p>
                )}
            </div>
            {otherHolds.length > 0 && (
                <ul className="m-0 flex list-none flex-col gap-2.5 border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-[18px] text-muted" data-testid="held-step-others">
                    {otherHolds.map((other) => (
                        <li key={other.id} className="flex min-w-0 flex-col gap-1.5" data-testid="held-step-other">
                            <span className="flex min-w-0 items-center gap-2">
                                {other.kind === 'held' ? <ShieldAlert size={12} className="shrink-0 text-faint" aria-hidden /> : <ShieldX size={12} className="shrink-0 text-faint" aria-hidden />}
                                <span className="min-w-0 truncate" title={other.title}>
                                    {other.title}
                                </span>
                            </span>
                            <HeldCommand command={other.command} />
                        </li>
                    ))}
                </ul>
            )}
            <Footer hold={hold} isReadOnly={!canAnswer} />
        </article>
    );
}

/**
 * A held step in the conversation: the card while it is open, then the folded row. An answer folds the card as soon as
 * the server took it. A send that failed keeps the card with Retry, which sends the same answer again; an answer the
 * server refused says why; a step someone else answered first, or that the person may no longer answer, reloads.
 */
export function HeldStep({ hold, otherHolds, threadId, isAnnounced }: { hold: StepHold; otherHolds?: StepHold[]; threadId: string; isAnnounced: boolean }) {
    const [pending, setPending] = useState<HoldReplyAnswer | null>(null);
    const [isEditing, setIsEditing] = useState(false);
    const [problem, setProblem] = useState<Problem | null>(null);
    const [lastBody, setLastBody] = useState<Body | null>(null);
    const [isForbidden, setIsForbidden] = useState(false);
    const [sent, setSent] = useState<{ answer: StepHoldAnswer; at: string } | null>(null);
    const [focusTick, setFocusTick] = useState(0);
    const answer = hold.answer ?? sent?.answer ?? null;
    const box = useHeightSwap<HTMLDivElement>(answer === null, 240);

    // A refused answer hides the buttons until the server says again that this person may answer.
    useEffect(() => {
        if (hold.canAnswer) {
            setIsForbidden(false);
        }
    }, [hold.canAnswer]);

    // After an answer, or the reload of a step someone answered first, the focus moves from the button that went away
    // to the row that replaced the card, or to the card's title while it is still open.
    useLayoutEffect(() => {
        if (focusTick > 0) {
            (box.current?.querySelector<HTMLElement>('summary') ?? box.current?.querySelector<HTMLElement>('h4'))?.focus({ preventScroll: true });
        }
    }, [focusTick, box]);

    const send = async (answered: Omit<Body, 'hold_ids'>) => {
        const body: Body = { ...answered, hold_ids: [...(otherHolds ?? []).map((other) => other.id), hold.id] };
        setPending(body.answer);
        setProblem(null);
        setLastBody(body);
        const result = await postAnswer(threadId, hold.id, body);

        if (result.kind === 'sent') {
            setSent({ answer: body.answer, at: new Date().toISOString() });
            setFocusTick((tick) => tick + 1);
            // From this reload on the server says how the step stands: a step it opened again asks for an answer again.
            router.reload({
                only: ['holds', 'messages'],
                onSuccess: () => {
                    setSent(null);
                    setPending(null);
                    setIsEditing(false);
                },
            });

            return;
        }

        if (result.kind === 'taken') {
            // Someone answered first: the reloaded step shows their answer.
            router.reload({
                only: ['holds', 'messages'],
                onFinish: () => {
                    setPending(null);
                    setIsEditing(false);
                    setFocusTick((tick) => tick + 1);
                },
            });

            return;
        }

        setPending(null);

        if (result.kind === 'forbidden') {
            setIsEditing(false);
            setIsForbidden(true);
            router.reload({ only: ['holds'] });

            return;
        }

        setProblem(result.kind === 'invalid' ? { kind: 'invalid', message: result.message } : { kind: 'failed' });
    };

    return (
        <div ref={box}>
            {answer === null || hold.kind === 'blocked' ? (
                <HeldStepCard hold={hold} otherHolds={otherHolds} isAnnounced={isAnnounced} isForbidden={isForbidden} pending={pending} isEditing={isEditing} problem={problem} onAnswer={send} onEdit={() => setIsEditing(true)} onCancelEdit={() => setIsEditing(false)} onRetry={() => lastBody !== null && send(lastBody)} />
            ) : (
                <HeldStepRow hold={hold} answer={answer} answeredAt={hold.answeredAt ?? sent?.at ?? null} />
            )}
        </div>
    );
}
