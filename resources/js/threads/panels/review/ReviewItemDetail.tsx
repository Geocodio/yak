import { router } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { Check, ExternalLink, Sparkles } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { RichTooltip, TipHint, TipTitle } from '@/components/RichTooltip';
import { FindingRating } from '@/components/prReviews/FindingRating';
import { SEVERITY_DOT } from '@/components/threads/reviews/reviewWords';
import { store as storeMessage } from '@/routes/threads/messages';
import { takeOff } from '@/routes/threads/review-items';
import { post as postReply, update as updateReply } from '@/routes/threads/review-items/reply';
import type { PanelProps } from '@/threads/panels';
import type { AddressItem, ReviewFindingDetail, ReviewTabItem } from '@/types/reviews';
import { ChangeDiff, DiscussionPanel, ProofPanel } from './FindingParts';
import { CodeExcerpt, Disclosure, ErrorLine, failureOptions, Sentence, StatusLine, StatusMark, TONE_TEXT } from './ReviewParts';
import { itemMessage, statusOf, type ReviewView } from './reviewTab';

const SEVERITY_WORD = { must_fix: 'Must fix', should_fix: 'Should fix', consider: 'Nit' } as const;
const REASONS = ['Intended behaviour', 'Out of scope', 'Not worth it', 'Wrong finding'];

function severityWord(item: ReviewTabItem): string {
    if (item.source === 'teammate') {
        return 'Change request';
    }

    return item.isQuestion ? 'Question' : item.severity === null ? 'Finding' : SEVERITY_WORD[item.severity];
}

function foundInWords(item: ReviewTabItem): string {
    switch (item.foundIn.kind) {
        case 'deep':
            return 'Found by deep review.';
        case 'github':
            return `${item.authorLogin ?? 'A teammate'} asked on GitHub.`;
        default:
            return item.foundIn.round === 1 ? 'Found in round 1, the fast review.' : `Found in round ${item.foundIn.round ?? ''}.`;
    }
}

/** A teammate's reply that waits for a person: editable, posted as the Yak app on one click. */
function ReplyReady({ threadId, item }: { threadId: string; item: AddressItem }) {
    const reply = item.reply;
    const [text, setText] = useState(reply?.body ?? '');
    const [isCopied, setIsCopied] = useState(false);

    if (reply === null || reply.status === 'posted') {
        return null;
    }

    const login = item.authorLogin ?? 'teammate';
    const post = (asComment: boolean) => router.post(postReply.url([threadId, item.id]), asComment ? { as_comment: true } : {}, { preserveScroll: true });

    return (
        <div className="mt-4 rounded-card border border-hair p-3" data-testid={`review-reply-${item.id}`} data-status={reply.status}>
            <label htmlFor={`review-reply-text-${item.id}`} className="text-[12.5px] font-semibold text-body">
                Reply to {login}, ready to post
            </label>
            <Textarea id={`review-reply-text-${item.id}`} rows={3} maxLength={4000} className="mt-1.5" value={text} disabled={!reply.canPost || reply.status === 'posting'} onChange={(event) => setText(event.target.value)} onBlur={() => text.trim() !== '' && text !== reply.body && router.put(updateReply.url([threadId, item.id]), { body: text }, { preserveScroll: true })} data-testid={`review-reply-text-${item.id}`} />
            {reply.status === 'failed' && (
                <ErrorLine tip={reply.error === null ? null : { title: "GitHub didn't take it", text: reply.error }} testId={`review-reply-failed-${item.id}`}>
                    The reply didn't post on GitHub.
                </ErrorLine>
            )}
            {reply.canPost && (
                <div className="mt-2 flex flex-wrap items-center gap-2">
                    {reply.status === 'failed' ? (
                        <>
                            <Button variant="secondary" onClick={() => post(true)} data-testid={`review-reply-as-comment-${item.id}`}>
                                Post as PR comment
                            </Button>
                            <Button variant="tertiary" onClick={() => { void navigator.clipboard?.writeText(text); setIsCopied(true); }} data-testid={`review-reply-copy-${item.id}`}>
                                {isCopied ? 'Copied' : 'Copy text'}
                            </Button>
                        </>
                    ) : (
                        <Button variant="primary" pending={reply.status === 'posting'} onClick={() => post(false)} data-testid={`review-reply-post-${item.id}`}>
                            Post reply
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

function Thumbs({ item }: { item: ReviewTabItem }) {
    return item.findingId === null || item.rating === null ? null : <FindingRating findingId={item.findingId} rating={item.rating} />;
}

/** What is true of the item now, in one quiet line. */
function Lead({ view, item }: { view: ReviewView; item: ReviewTabItem }) {
    const next = view.review.round + 1;

    switch (item.state) {
        case 'confirmed':
            return <StatusLine mark="check" title={item.confirmedInRound === null ? 'Confirmed by Yak' : `Confirmed by Yak in round ${item.confirmedInRound}`} detail={item.reason} testId="review-detail-confirmed" />;
        case 'fixed':
            return <StatusLine mark="ring" title="Fixed, check pending" detail={`The fix is pushed; round ${next} re-checks it.`} testId="review-detail-fixed" />;
        case 'fixing':
        case 'queued':
            return <StatusLine mark="ring" title={item.state === 'queued' ? 'Queued for Yak' : 'Yak is fixing this'} detail={`Nothing for you to do. Round ${next} checks the fix.`} testId="review-detail-fixing" />;
        case 'left':
            return <StatusLine mark="dash" title="Yak left this as is" detail={item.reason} testId="review-detail-left" />;
        case 'wont_fix':
            return <StatusLine mark="dash" title="Won't fix" detail={item.reason ?? 'Later reviews skip it unless these lines change.'} testId="review-detail-wont-fix" />;
        case 'withdrawn':
            return <StatusLine mark="dash" title={item.source === 'teammate' ? 'Withdrawn' : 'Withdrawn by deep review'} detail={item.reason} testId="review-detail-withdrawn" />;
        case 'decided':
            return <StatusLine mark="check" title={item.answer === null ? 'Decided' : `${item.answer.byName} chose “${item.answer.choices.join(', ') || item.answer.note}”`} detail={item.reason ?? (item.answer?.choices.length ? item.answer.note : null)} testId="review-detail-decided" />;
        case 'held':
            return <StatusLine mark="warn" title="The fix didn't pass" detail={item.reason} testId="review-detail-held" />;
        default:
            return null;
    }
}

/**
 * One review item in detail: what is wrong, where, the code, and what is true of it now. For a settled item one quiet
 * line says so; the fix, the evidence and the discussion are collapsed rows with a summary. The actions send the
 * person's own message to Yak, so the thread records who asked for what.
 */
export function ReviewItemDetail({ thread, canDrive, diff = null, onOpenFile, onAskYak, reviews, view, item, finding, back }: PanelProps & { view: ReviewView; item: ReviewTabItem; finding: ReviewFindingDetail | null; back: ReactNode }) {
    const [isDontFixOpen, setIsDontFixOpen] = useState(false);
    const [reason, setReason] = useState<string | null>(null);
    const [note, setNote] = useState('');
    const [isSending, setIsSending] = useState(false);
    const [failed, setFailed] = useState<{ retry: () => void; title: string; text: string } | null>(null);
    const status = statusOf(item, view.review.tier?.level === 'quick');
    const planItem = reviews?.address?.plan?.items.find((candidate) => candidate.key === item.key) ?? null;
    const send = (message: string) => {
        setIsSending(true);
        setFailed(null);
        router.post(storeMessage.url(thread.id), { message }, { preserveScroll: true, onFinish: () => setIsSending(false), onSuccess: () => setIsDontFixOpen(false), ...failureOptions((reason) => setFailed({ ...reason, retry: () => send(message) })) });
    };
    const dontFix = () => {
        if (planItem?.canTakeOff !== true) {
            send(itemMessage('dont_fix', item, [reason === null ? null : `Reason: ${reason}.`, note].filter(Boolean).join(' ')));

            return;
        }
        setFailed(null);
        router.post(takeOff.url([thread.id, planItem.id]), {}, { preserveScroll: true, ...failureOptions((cause) => setFailed({ ...cause, retry: dontFix })) });
    };
    const isSettled = ['confirmed', 'decided', 'withdrawn', 'wont_fix'].includes(item.state);
    const isOpen = item.state === 'open';
    const place = item.file === null ? null : `${item.file}${item.line === null ? '' : `:${item.line}`}`;
    const proofWords = finding?.proof === 'reproduced' ? 'Reproduced with a failing test' : finding?.proof === 'traced' ? 'Traced through the code' : 'What Yak checked';
    const threads = finding?.discussion.threads ?? [];
    const comments = threads.reduce((sum, entry) => sum + entry.comments.length, 0);
    const shaTip = item.sha === null ? null : (
        <>
            <TipTitle>
                <span className="font-mono">{item.sha}</span>
            </TipTitle>
            Pushed by Yak for this item.
            <TipHint>Opens the commit on GitHub</TipHint>
        </>
    );

    return (
        <>
            <div className="flex-1 overflow-y-auto px-5 pt-4 pb-6" data-testid={`review-detail-${item.key}`}>
                {back}
                <div className="flex min-h-5 items-center gap-2 text-[12.5px] text-muted" data-testid="review-detail-meta">
                    <span aria-hidden className={cn('size-2 flex-none rounded-pill', item.source === 'teammate' ? 'bg-info' : item.isQuestion ? 'border-[1.5px] border-info' : item.severity === null ? 'bg-faint' : SEVERITY_DOT[item.severity])} />
                    <RichTooltip
                        side="bottom"
                        content={
                            <>
                                <TipTitle>{[severityWord(item), item.category].filter(Boolean).join(' · ')}</TipTitle>
                                {foundInWords(item)}
                            </>
                        }
                    >
                        <span tabIndex={0} className="cursor-help rounded focus-visible:outline-2 focus-visible:outline-accent" data-testid="review-detail-severity">
                            {severityWord(item)}
                        </span>
                    </RichTooltip>
                    {item.authorLogin !== null && <span>· {item.authorLogin}</span>}
                    <span className="ml-auto inline-flex items-center gap-1.5 whitespace-nowrap" data-testid="review-detail-state">
                        <StatusMark mark={status.mark} />
                        <span className={TONE_TEXT[status.tone]}>{status.words}</span>
                    </span>
                </div>
                <h3 className="m-0 mt-2 mb-1 text-[15px] leading-[22px] font-semibold tracking-[-0.003em] text-body" data-testid="review-detail-sentence">
                    <Sentence text={item.sentence} />
                </h3>
                {place !== null && <p className="m-0 font-mono text-[11.5px] text-muted">{place}</p>}
                <Lead view={view} item={item} />
                {item.reply !== null && item.reply.status === 'posted' && (
                    <p className="m-0 mt-2 flex items-start gap-2 text-[12.5px] leading-[18px] text-muted" data-testid="review-detail-reply">
                        <Check size={12} aria-hidden className="mt-[3px] shrink-0" />
                        <span>
                            Replied on GitHub: <q>{item.reply.body}</q>
                        </span>
                    </p>
                )}
                {planItem !== null && <ReplyReady threadId={thread.id} item={planItem} />}
                {!isSettled && item.file !== null && item.line !== null && <CodeExcerpt threadId={thread.id} diff={diff} repo={view.review.pullRequest.repo} file={item.file} line={item.line} testId="review-detail-code" onOpenFile={onOpenFile === undefined ? undefined : () => onOpenFile(item.file ?? '')} isWaking={thread.sandboxState === 'starting'} />}
                {isDontFixOpen && (
                    <div className="mt-4 rounded-card border border-hair p-3" data-testid="review-dont-fix-form">
                        <p className="m-0 text-[13px] font-semibold text-body">Why not fix it?</p>
                        <div className="mt-2 flex flex-wrap gap-1.5">
                            {REASONS.map((entry) => (
                                <button key={entry} type="button" aria-pressed={reason === entry} onClick={() => setReason(reason === entry ? null : entry)} className={cn('h-7 cursor-pointer rounded-pill border px-2.5 text-[12px]', reason === entry ? 'border-accent bg-accent-soft text-body' : 'border-hair-strong text-muted hover:text-body')} data-testid={`review-dont-fix-reason-${entry.toLowerCase().replaceAll(' ', '-')}`}>
                                    {entry}
                                </button>
                            ))}
                        </div>
                        <Textarea rows={2} maxLength={2000} className="mt-2" aria-label="Add a note" placeholder="Add a note (optional)" value={note} onChange={(event) => setNote(event.target.value)} data-testid="review-dont-fix-note" />
                        <div className="mt-2 flex justify-end gap-2">
                            <Button variant="tertiary" onClick={() => setIsDontFixOpen(false)} data-testid="review-dont-fix-cancel">
                                Cancel
                            </Button>
                            <Button
                                variant="secondary"
                                disabled={reason === null && note.trim() === ''}
                                pending={isSending}
                                onClick={dontFix}
                                data-testid="review-dont-fix-confirm"
                            >
                                Don't fix
                            </Button>
                        </div>
                    </div>
                )}
                {finding?.change != null && (
                    <Disclosure
                        label={item.sha !== null ? 'The fix' : 'Proposed fix'}
                        aux={
                            item.sha !== null && shaTip !== null ? (
                                <RichTooltip content={shaTip}>
                                    <a href={item.commitUrl ?? '#'} target="_blank" rel="noreferrer" className="font-mono hover:text-body hover:underline" data-testid="review-detail-sha">
                                        {item.sha}
                                    </a>
                                </RichTooltip>
                            ) : (
                                'small change'
                            )
                        }
                        isOpenAtFirst={isOpen || item.sha !== null}
                        testId="review-detail-fix"
                    >
                        <ChangeDiff change={finding.change} />
                        {item.commitUrl !== null && (
                            <p className="m-0 mt-2 text-[12px] text-muted">
                                Yak's suggestion; the pushed change is in{' '}
                                <a href={item.commitUrl} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-accent-text hover:underline">
                                    the commit <ExternalLink size={11} aria-hidden />
                                </a>
                            </p>
                        )}
                    </Disclosure>
                )}
                {finding?.change == null && item.sha !== null && (
                    <Disclosure label="The fix" aux={<span className="font-mono">{item.sha}</span>} testId="review-detail-fix">
                        <a href={item.commitUrl ?? '#'} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-[12.5px] text-accent-text hover:underline" data-testid="review-detail-view-commit">
                            View commit <ExternalLink size={11} aria-hidden />
                        </a>
                    </Disclosure>
                )}
                {finding !== null && (finding.proofRun !== null || finding.evidence !== null) && (
                    <Disclosure label="Evidence" aux={proofWords} testId="review-detail-evidence">
                        <ProofPanel finding={finding} />
                    </Disclosure>
                )}
                {finding !== null && (
                    <Disclosure label="Discussion" aux={comments > 0 ? `${comments} ${comments === 1 ? 'comment' : 'comments'}` : finding.placement === 'capped' ? 'not posted' : 'on GitHub'} testId="review-detail-discussion">
                        <DiscussionPanel finding={finding} />
                        {finding.githubUrl !== null && (
                            <a href={finding.githubUrl} target="_blank" rel="noreferrer" className="mt-2 inline-flex items-center gap-1 text-[12.5px] text-accent-text hover:underline" data-testid="review-detail-github">
                                Open the thread on GitHub <ExternalLink size={11} aria-hidden />
                            </a>
                        )}
                    </Disclosure>
                )}
                {item.state === 'decided' && item.answer?.note && <p className="m-0 mt-3 text-[12.5px] text-muted">Note: {item.answer.note}</p>}
            </div>
            {canDrive && (
                <div className="flex shrink-0 flex-wrap items-center gap-2 border-t border-hair px-5 py-3" data-testid="review-detail-actions">
                    {isOpen && (
                        <>
                            <Button variant="primary" pending={isSending} onClick={() => send(itemMessage('fix', item))} data-testid="review-fix-it">
                                Fix it
                            </Button>
                            <Button variant="secondary" onClick={() => setIsDontFixOpen(true)} data-testid="review-dont-fix">
                                Don't fix
                            </Button>
                        </>
                    )}
                    {item.state === 'queued' && planItem?.canTakeOff === true && (
                        <Button variant="secondary" onClick={() => setIsDontFixOpen(true)} data-testid="review-dont-fix">
                            Don't fix
                        </Button>
                    )}
                    {(item.state === 'left' || item.state === 'wont_fix') && (
                        <Button variant="secondary" pending={isSending} onClick={() => send(itemMessage('fix_anyway', item))} data-testid="review-fix-anyway">
                            Fix it anyway
                        </Button>
                    )}
                    {onAskYak !== undefined && (
                        <Button variant="tertiary" icon={<Sparkles size={12} />} onClick={() => onAskYak(`About ${place ?? item.key}: `)} data-testid="review-ask-yak">
                            Ask Yak
                        </Button>
                    )}
                    {failed !== null && (
                        <ErrorLine
                            tip={failed}
                            actions={
                                <button type="button" onClick={failed.retry} className="cursor-pointer text-accent-text hover:underline" data-testid="review-action-retry">
                                    Retry
                                </button>
                            }
                            testId="review-action-failed"
                        >
                            Couldn't save.
                        </ErrorLine>
                    )}
                    <span className="ml-auto">
                        <Thumbs item={item} />
                    </span>
                </div>
            )}
        </>
    );
}
