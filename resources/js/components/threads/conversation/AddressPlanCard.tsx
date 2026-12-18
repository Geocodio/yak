import { router } from '@inertiajs/react';
import { Badge, Button, Textarea, cn } from '@geocodio/console-ui';
import { Check, ListChecks } from 'lucide-react';
import { useState } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { planGroups, roundLine, statusWord } from '@/components/threads/reviews/reviewAddress';
import { SEVERITY_DOT, TIER_LABEL, initialsOfLogin } from '@/components/threads/reviews/reviewWords';
import { store as storeMessage } from '@/routes/threads/messages';
import { takeOff } from '@/routes/threads/review-items';
import { post as postReply, update as updateReply } from '@/routes/threads/review-items/reply';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import type { AddressItem, AddressPlan, AddressRound } from '@/types/reviews';

const STATUS_TONE: Partial<Record<AddressItem['status'], string>> = { fixed: 'text-ok', held: 'text-warn', fixing: 'text-info', asking: 'text-warn' };

/** A teammate's reply that waits for a person: editable, posted as the Yak app on one click. */
function ReplyReadyCard({ threadId, item }: { threadId: string; item: AddressItem }) {
    const reply = item.reply;
    const [text, setText] = useState(reply?.body ?? '');
    const [isCopied, setIsCopied] = useState(false);

    if (reply === null) {
        return null;
    }

    const login = item.authorLogin ?? 'teammate';
    const isPosting = reply.status === 'posting';
    const post = (asComment: boolean) => router.post(postReply.url([threadId, item.id]), asComment ? { as_comment: true } : {}, { preserveScroll: true });

    if (reply.status === 'posted') {
        return (
            <p className="m-0 mt-1 inline-flex items-center gap-1 text-[12px] text-muted" data-testid={`review-reply-posted-${item.id}`}>
                <Check size={12} aria-hidden />
                Reply to {login} posted
            </p>
        );
    }

    return (
        <div className={cn('mt-2 rounded-control border p-2.5', reply.status === 'failed' ? 'border-fail/40 bg-fail-soft' : 'border-hair bg-app')} data-testid={`review-reply-${item.id}`} data-status={reply.status}>
            <label htmlFor={`review-reply-text-${item.id}`} className="text-[12px] font-semibold text-body">
                Reply to {login}, ready to post
            </label>
            <Textarea
                id={`review-reply-text-${item.id}`}
                rows={3}
                maxLength={4000}
                className="mt-1.5"
                value={text}
                disabled={!reply.canPost || isPosting}
                onChange={(event) => setText(event.target.value)}
                onBlur={() => text.trim() !== '' && text !== reply.body && router.put(updateReply.url([threadId, item.id]), { body: text }, { preserveScroll: true })}
                data-testid={`review-reply-text-${item.id}`}
            />
            {reply.status === 'failed' && (
                <p role="alert" className="m-0 mt-1.5 text-[12px] text-fail" data-testid={`review-reply-failed-${item.id}`}>
                    GitHub didn't take the reply
                </p>
            )}
            {reply.canPost && (
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    {reply.status === 'failed' ? (
                        <>
                            <Button variant="secondary" onClick={() => post(true)} data-testid={`review-reply-as-comment-${item.id}`}>
                                Post as PR comment
                            </Button>
                            <Button
                                variant="tertiary"
                                onClick={() => {
                                    void navigator.clipboard?.writeText(text);
                                    setIsCopied(true);
                                }}
                                data-testid={`review-reply-copy-${item.id}`}
                            >
                                {isCopied ? 'Copied' : 'Copy text'}
                            </Button>
                        </>
                    ) : (
                        <Button variant="primary" pending={isPosting} onClick={() => post(false)} data-testid={`review-reply-post-${item.id}`}>
                            Post reply
                        </Button>
                    )}
                    <span className="text-[11.5px] text-muted">Posts as the Yak app and names you as the person who decided.</span>
                </div>
            )}
        </div>
    );
}

function PlanItem({ threadId, item }: { threadId: string; item: AddressItem }) {
    const actions = useReviewCodeActions();
    const place = item.file === null ? null : `${item.file}:${item.line ?? ''}`;

    return (
        <li className="flex gap-2.5 px-3 py-2" data-testid={`plan-item-${item.id}`} data-status={item.status}>
            <span aria-hidden className={cn('mt-[7px] size-1.5 shrink-0 rounded-pill', item.severity === null ? 'bg-faint' : item.isQuestion ? 'border border-faint' : SEVERITY_DOT[item.severity])} />
            {item.source === 'teammate' ? <PersonAvatar name={item.authorLogin ?? '?'} initials={initialsOfLogin(item.authorLogin ?? '?')} size={18} /> : <YakAvatar className="size-[18px] shrink-0 rounded-[6px]" />}
            <div className="min-w-0 flex-1">
                <div className="flex items-baseline gap-2">
                    {place === null ? (
                        <span className="text-[12px] text-muted">{item.source === 'teammate' ? `${item.authorLogin}'s review` : 'Review body'}</span>
                    ) : actions !== null && item.findingId !== null ? (
                        <button type="button" onClick={() => actions.openFinding(item.pullRequest, item.findingId ?? 0)} className="min-w-0 cursor-pointer truncate font-mono text-[12px] text-muted hover:text-accent-text hover:underline" title={`Show ${place} in the code`}>
                            {place}
                        </button>
                    ) : (
                        <span className="min-w-0 truncate font-mono text-[12px] text-muted" title={place}>{place}</span>
                    )}
                    <span className={cn('ml-auto shrink-0 text-[12px]', STATUS_TONE[item.status] ?? 'text-muted')} data-testid={`plan-item-status-${item.id}`}>{statusWord(item)}</span>
                </div>
                <p className="m-0 mt-0.5 text-[13px] leading-snug text-body">{item.summary}</p>
                {item.why !== null && <p className="m-0 mt-0.5 text-[12px] text-muted" data-testid={`plan-item-why-${item.id}`}>{item.why}</p>}
                {item.group === 'asking' && (
                    <a href="#card-review-questions" className="mt-0.5 inline-block text-[12px] text-accent-text hover:underline">
                        Answer on the question card
                    </a>
                )}
                {item.canTakeOff && (
                    <button type="button" onClick={() => router.post(takeOff.url([threadId, item.id]), {}, { preserveScroll: true })} className="mt-0.5 cursor-pointer text-[12px] text-muted underline hover:text-body" data-testid={`plan-item-take-off-${item.id}`}>
                        Take off the plan
                    </button>
                )}
                <ReplyReadyCard threadId={threadId} item={item} />
            </div>
        </li>
    );
}

/**
 * The plan of an address turn. It is Yak's own turn, so it stays live: items move from queued to fixed, and a person can
 * take an item off before Yak reaches it. Every item Yak decided alone carries one line of why.
 */
export function AddressPlanCard({ threadId, plan }: { threadId: string; plan: AddressPlan }) {
    const isSeveral = plan.pullRequests.length > 1;
    const left = plan.items.filter((item) => item.status === 'skipped' && item.why?.startsWith('The pull request was')).length;
    const closedNumber = plan.closedNote?.match(/^#(\d+)/)?.[1];

    return (
        <section className="ml-9 overflow-hidden rounded-card border border-hair bg-panel" aria-label="Plan for the review feedback" data-testid="address-plan" data-running={plan.isRunning}>
            <header className="flex flex-wrap items-center gap-2 px-3 py-2.5 text-[13px]">
                <ListChecks size={14} aria-hidden className="text-muted" />
                <strong className="font-semibold text-body">Addressing review feedback</strong>
                {plan.pullRequests.map((pullRequest) => (
                    <span key={`${pullRequest.repo}#${pullRequest.number}`} className="tnum rounded-chip bg-panel-2 px-1.5 font-mono text-[12px] text-body">#{pullRequest.number}</span>
                ))}
                {plan.tier !== null && (
                    <span className="ml-auto" data-testid="address-plan-tier">
                        <Badge tone={plan.tier === 'careful' ? 'accent' : 'neutral'}>{TIER_LABEL[plan.tier]}</Badge>
                    </span>
                )}
            </header>
            {plan.closedNote !== null && (
                <div className="flex flex-wrap items-center gap-2 border-t border-hair bg-warn-soft px-3 py-2 text-[12.5px] text-warn" data-testid="address-plan-closed">
                    <span className="min-w-0 flex-1">{plan.closedNote}</span>
                    {left > 0 && closedNumber !== undefined && (
                        <Button variant="secondary" onClick={() => router.post(storeMessage.url(threadId), { message: `Open a follow-up pull request for the ${left} review ${left === 1 ? 'item' : 'items'} left on #${closedNumber}.` }, { preserveScroll: true })} data-testid="address-plan-follow-up">
                            Open a follow-up PR with the {left} left
                        </Button>
                    )}
                </div>
            )}
            {planGroups(plan.items).map((group) => (
                <div key={group.key} className="border-t border-hair" data-testid={`address-plan-group-${group.key}`}>
                    <h3 className="m-0 px-3 pt-2 text-[11px] font-semibold uppercase tracking-[0.04em] text-muted">
                        {group.title} · {group.items.length}
                    </h3>
                    {(isSeveral ? plan.pullRequests : [null]).map((pullRequest) => {
                        const items = pullRequest === null ? group.items : group.items.filter((item) => item.pullRequest.number === pullRequest.number && item.pullRequest.repo === pullRequest.repo);

                        return items.length === 0 ? null : (
                            <div key={pullRequest === null ? 'all' : `${pullRequest.repo}#${pullRequest.number}`}>
                                {pullRequest !== null && <p className="m-0 px-3 pt-1.5 font-mono text-[12px] text-muted">#{pullRequest.number}</p>}
                                <ul className="m-0 flex list-none flex-col divide-y divide-hair p-0">
                                    {items.map((item) => (
                                        <PlanItem key={item.id} threadId={threadId} item={item} />
                                    ))}
                                </ul>
                            </div>
                        );
                    })}
                </div>
            ))}
        </section>
    );
}

/** What an address round did, as history: one line, no buttons. */
export function AddressRoundLine({ round }: { round: AddressRound }) {
    return (
        <div className="ml-9 flex items-center gap-2 py-1 text-[12.5px] text-muted" data-testid={`address-round-${round.id}`}>
            <Check size={13} aria-hidden className="shrink-0 text-ok" />
            <span>{roundLine(round)}</span>
        </div>
    );
}
