import { router } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { ExternalLink } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { FindingRating } from '@/components/prReviews/FindingRating';
import { Prose } from '@/components/Prose';
import { emptyAnswer } from '@/components/tasks/questions/answers';
import { QuestionBody } from '@/components/tasks/questions/QuestionBody';
import { post as postReply, update as updateReply } from '@/routes/threads/review-items/reply';
import type { PanelProps } from '@/threads/panels';
import type { AddressItem, ReviewFindingDetail, ReviewTabItem } from '@/types/reviews';
import { ChangeDiff, DiscussionPanel, ProofPanel } from './FindingParts';
import { CodeExcerpt, Disclosure, ErrorLine, Sentence, StatusMark } from './ReviewParts';
import { STATUS_SURFACE, STATUS_TEXT } from './ReviewStatusParts';
import { isReplyWaiting, itemView, type ItemAction, type Mark, type ReviewView } from './reviewTab';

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
        <div className="mt-4 rounded-card border border-hair-strong p-3" data-testid={`review-reply-${item.id}`} data-status={reply.status}>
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

/** Who found the item, and where in the code. */
export function ItemMeta({ item }: { item: ReviewTabItem }) {
    const who = item.source === 'teammate' ? `${item.authorLogin ?? 'A teammate'} asked for this` : item.source === 'deep' ? 'Found by deep review' : 'Found by Yak';

    return (
        <div className="flex min-h-5 items-center gap-2 text-[12.5px] text-muted" data-testid="review-detail-meta">
            <span className="min-w-0 truncate">
                {who}
                {item.file !== null && (
                    <>
                        {' · '}
                        <span className="font-mono text-[11.5px]" title={item.file}>{item.file.split('/').pop()}{item.line === null ? '' : `:${item.line}`}</span>
                    </>
                )}
            </span>
            {item.findingId !== null && item.rating !== null && <span className="ml-auto shrink-0"><FindingRating findingId={item.findingId} rating={item.rating} /></span>}
        </div>
    );
}

/** What the footer of an item says about it now: a mark, a few words, and what else is true. */
function footerOf(view: ReviewView, item: ReviewTabItem): { title: ReactNode; aside?: string | null; mark: Mark; tone: keyof typeof STATUS_SURFACE } {
    const shown = itemView(item, view.status);
    const sha = item.sha === null ? null : item.commitUrl === null ? <span className="font-mono">{item.sha}</span> : <a href={item.commitUrl} target="_blank" rel="noreferrer" className="font-mono hover:underline" data-testid="review-detail-sha">{item.sha}</a>;
    const replied = item.reply?.status === 'posted' ? 'Replied on GitHub' : null;

    if (shown.word === 'Queued') {
        return { ...shown, title: 'Queued', aside: item.request?.kind === 'revert' ? 'Revert' : item.request?.option };
    }

    switch (item.state) {
        case 'fixing': return { ...shown, title: item.request?.kind === 'revert' ? 'Yak is reverting this' : 'Yak is fixing this' };
        case 'fixed': return { ...shown, title: sha === null ? 'Fixed' : <>Fixed in {sha}</>, aside: replied ?? 'Not checked yet' };
        case 'confirmed': return { ...shown, title: sha === null ? 'Fixed and checked' : <>Fixed and checked {sha}</>, aside: replied };
        case 'held': return { ...shown, title: 'The fix failed' };
        case 'wont_fix': return { ...shown, title: "Won't fix", aside: replied };
        case 'decided': return { ...shown, title: 'Decided', aside: replied };
        default: return { ...shown, title: shown.word };
    }
}

/**
 * One review item: what is wrong, where, the code, and, at the bottom, what is true of it now with what a person can
 * press. A choice Yak made by itself shows the other options, and one press asks for another one.
 */
export function ReviewItemDetail({ thread, canDrive, diff = null, onOpenFile, reviews, view, item, finding, refusal, onPress, loadError }: PanelProps & { view: ReviewView; item: ReviewTabItem; finding: ReviewFindingDetail | null; refusal: string | null; onPress: (action: ItemAction, option?: string) => void; loadError: ReactNode }) {
    const [switchTo, setSwitchTo] = useState<string | null>(null);
    const planItem = reviews?.address?.plan?.items.find((candidate) => candidate.key === item.key) ?? null;
    const footer = footerOf(view, item);
    const isSettled = ['confirmed', 'decided', 'withdrawn', 'wont_fix', 'left', 'fixed'].includes(item.state);
    const choice = item.state === 'fixing' ? null : item.choice;
    const canSwitch = canDrive && isSettled && item.request === null;
    const picked = canSwitch ? switchTo : (item.request?.option ?? null);
    const threads = finding?.discussion.threads ?? [];
    const comments = threads.reduce((sum, entry) => sum + entry.comments.length, 0);
    const button = (label: string, action: ItemAction, testId: string, variant: 'primary' | 'secondary' | 'tertiary') => <Button variant={variant} onClick={() => onPress(action)} className="max-sm:h-11" data-testid={testId}>{label}</Button>;
    const buttons = item.request !== null && item.state !== 'fixing' ? (
        item.request.canUndo && button('Undo', 'undo', 'review-undo', 'tertiary')
    ) : item.state === 'held' ? (
        <>
            {button('Try again', 'retry', 'review-try-again', 'primary')}
            {button("Don't fix", 'dismiss', 'review-dont-fix', 'secondary')}
        </>
    ) : item.state === 'open' || item.state === 'queued' ? (
        <>
            {footer.title !== 'Next' && button('Fix it', 'fix', 'review-fix-it', 'secondary')}
            {button("Don't fix", 'dismiss', 'review-dont-fix', 'tertiary')}
        </>
    ) : item.state === 'left' || item.state === 'wont_fix' ? (
        button('Fix it', 'fix', 'review-fix-it', 'secondary')
    ) : (item.state === 'fixed' || item.state === 'confirmed') && item.sha !== null ? (
        button('Revert', 'revert', 'review-revert', 'tertiary')
    ) : null;

    return (
        <>
            <div className="@container px-5 pt-4 pb-5" data-testid={`review-detail-${item.key}`}>
                <ItemMeta item={item} />
                <h3 className="m-0 mt-2 mb-0 text-[15px] leading-[22px] font-semibold tracking-[-0.003em] text-body" data-testid="review-detail-sentence">
                    <Sentence text={item.sentence} />
                </h3>
                {finding !== null && finding.restHtml !== '' && <div className="mt-2" data-testid="review-detail-body"><Prose html={finding.restHtml} className="text-[13px]" /></div>}
                {loadError}
                {item.answer !== null && (
                    <p className="m-0 mt-2 text-[13px] leading-5 text-body" data-testid="review-detail-answer">
                        {item.answer.byName} {item.answer.choices.length > 0 ? `chose “${item.answer.choices.join(', ')}”` : 'answered'}
                        {item.answer.note !== null && item.answer.note !== '' && <span className="block whitespace-pre-line text-muted">{item.answer.note}</span>}
                    </p>
                )}
                {item.reason !== null && item.reason !== '' && <p className="m-0 mt-2 text-[13px] leading-5 text-body" data-testid="review-detail-reason">{item.reason}</p>}
                {item.reply !== null && item.reply.status === 'posted' && <blockquote className="m-0 mt-3 rounded-control bg-panel-2 px-3 py-2 text-[13px] leading-5 text-body" data-testid="review-detail-reply">{item.reply.body}</blockquote>}
                {planItem !== null && isReplyWaiting({ reply: planItem.reply }) && <ReplyReady threadId={thread.id} item={planItem} />}
                {choice !== null && (
                    <div role="radiogroup" aria-label="Options" className="mt-3.5" data-testid="review-choice">
                        <QuestionBody
                            question={{ id: item.key, context: [], multiSelect: false, options: [{ label: choice.label, description: `Yak chose this · ${choice.reason}`, attachments: [], previewHtml: null }, ...choice.options.map((option) => ({ ...option, attachments: [], previewHtml: null }))] }}
                            answer={{ ...emptyAnswer(), choices: [picked ?? choice.label] }}
                            who="Yak"
                            onChange={({ choices }) => setSwitchTo(choices[0] === undefined || choices[0] === choice.label ? null : choices[0])}
                            isLocked={!canSwitch}
                            canWrite={false}
                        />
                    </div>
                )}
                {finding?.change != null ? (
                    <div className="mt-4"><ChangeDiff change={finding.change} /></div>
                ) : (
                    item.file !== null && item.line !== null && <CodeExcerpt threadId={thread.id} diff={diff} repo={view.review.pullRequest.repo} file={item.file} line={item.line} testId="review-detail-code" onOpenFile={onOpenFile === undefined ? undefined : () => onOpenFile(item.file ?? '')} isWaking={thread.sandboxState === 'starting'} />
                )}
                {finding !== null && (finding.proofRun !== null || finding.evidence !== null) && (
                    <Disclosure label="Evidence" aux={finding.proof === 'reproduced' ? 'Reproduced with a failing test' : finding.proof === 'traced' ? 'Traced through the code' : undefined} testId="review-detail-evidence">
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
            </div>
            <div className="sticky bottom-0 z-1 mt-auto bg-panel">
                {refusal !== null && <div className="border-t border-hair px-5 py-1"><ErrorLine testId="review-action-failed">{refusal}</ErrorLine></div>}
                {canSwitch && switchTo !== null ? (
                    <div className="flex min-h-14 flex-wrap items-center justify-end gap-2 border-t border-hair bg-app px-5 py-3" data-testid="review-switch">
                        <Button variant="tertiary" onClick={() => setSwitchTo(null)} className="max-sm:h-11" data-testid="review-keep-choice">Keep it</Button>
                        <Button variant="primary" onClick={() => { onPress('option', switchTo); setSwitchTo(null); }} className="max-sm:h-11" data-testid="review-use-option">Use this instead</Button>
                    </div>
                ) : (
                    <div className={cn('flex min-h-14 flex-wrap items-center gap-x-2 gap-y-1 border-t border-hair px-5 py-2.5 text-[13.5px]', STATUS_SURFACE[footer.tone])} data-testid="review-detail-footer">
                        <span className={STATUS_TEXT[footer.tone]}><StatusMark mark={footer.mark} /></span>
                        <strong className="font-semibold text-body" role="status" data-testid="review-detail-state">{footer.title}</strong>
                        {footer.aside !== undefined && footer.aside !== null && <span className="min-w-0 truncate text-[12.5px] text-muted">{footer.aside}</span>}
                        {canDrive && <span className="ml-auto flex items-center gap-2">{buttons}</span>}
                    </div>
                )}
            </div>
        </>
    );
}
